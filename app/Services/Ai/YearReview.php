<?php

namespace App\Services\Ai;

use App\Models\AiHypothesis;
use App\Models\AiYear;
use App\Models\Entry;
use App\Models\HealthDay;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The yearly review, in two model runs with the writer in between.
 *
 * First it reads the whole year and asks a few questions — some of them about
 * things the journal can answer, so the review can hold memory against what was
 * written at the time. Then it reads the year again together with the answers
 * and writes the review.
 *
 * Counting is done here, never by the model: it gets the totals as facts, and
 * the dates and quotes it returns are checked against the entries before they
 * are stored.
 */
class YearReview
{
    /** Below this there is no year to talk about. */
    public const MIN_ENTRIES = 10;

    private const MAX_QUESTIONS = 6;

    /** Fewer nights than this say nothing about a year of sleep. */
    private const MIN_NIGHTS = 14;

    /** Thinking counts into this too, and a year gives it plenty to think about. */
    private const MAX_TOKENS = 48000;

    private const MONTHS = [
        1 => 'január', 'február', 'marec', 'apríl', 'máj', 'jún',
        'júl', 'august', 'september', 'október', 'november', 'december',
    ];

    public function __construct(private LanguageModel $model, private JournalFormatter $format) {}

    /** Does the step the review is waiting for. */
    public function advance(AiYear $review): void
    {
        match ($review->status) {
            AiYear::READING => $this->ask($review),
            AiYear::WRITING => $this->write($review),
            default => null,
        };
    }

    /**
     * Entries whose *local* date falls into the year — see
     * Companion::entriesOn() for why the UTC column alone is not enough.
     *
     * @return Collection<int, Entry>
     */
    public function entriesIn(User $user, int $year): Collection
    {
        $start = Carbon::create($year, 1, 1, 0, 0, 0, 'UTC');

        return $user->entries()
            ->whereBetween('entry_date', [$start->copy()->subDay(), $start->copy()->addYear()->addDay()])
            ->orderBy('entry_date')
            ->get()
            ->filter(fn (Entry $entry) => $entry->localDate()->year === $year)
            ->values();
    }

    private function ask(AiYear $review): void
    {
        $entries = $this->entriesIn($review->user, $review->year);
        $health = $this->healthIn($review->user, $review->year);

        $completion = $this->model->complete(
            system: $this->questionsPrompt(),
            user: $this->input($review, $entries, $health),
            schema: $this->questionsSchema(),
            maxTokens: self::MAX_TOKENS,
            effort: 'high',
        );

        $questions = collect($completion->json()['questions'] ?? [])
            ->filter(fn ($q) => trim($q['text'] ?? '') !== '')
            ->take(self::MAX_QUESTIONS)
            ->values()
            ->map(fn ($q, $i) => [
                'id' => "{$review->year}-".($i + 1),
                'text' => trim($q['text']),
                'why' => trim($q['why'] ?? ''),
                'options' => collect($q['options'] ?? [])->map(fn ($o) => trim($o))->filter()->unique()->take(12)->values()->all(),
            ])
            ->all();

        $this->finish($review, $completion, [
            'status' => AiYear::QUESTIONS,
            'questions' => $questions,
            'health' => $this->healthTotals($health),
        ]);
    }

    private function write(AiYear $review): void
    {
        $entries = $this->entriesIn($review->user, $review->year);
        $health = $this->healthIn($review->user, $review->year);

        $completion = $this->model->complete(
            system: $this->reviewPrompt(),
            user: $this->input($review, $entries, $health)."\n\n".$this->answers($review),
            schema: $this->reviewSchema(),
            maxTokens: self::MAX_TOKENS,
            effort: 'high',
        );

        $this->finish($review, $completion, [
            'status' => AiYear::READY,
            'review' => $this->checked($completion->json(), $entries, $review),
            'health' => $this->healthTotals($health),
        ]);
    }

    /** @param  array<string, mixed>  $result */
    private function finish(AiYear $review, Completion $completion, array $result): void
    {
        $review->update([
            ...$result,
            'claimed_at' => null,
            'attempts' => 0,
            'model' => $completion->model,
            'input_tokens' => $review->input_tokens + $completion->inputTokens,
            'output_tokens' => $review->output_tokens + $completion->outputTokens,
        ]);
    }

    /* ------------------------------------------------------------- input --- */

    /**
     * @param  Collection<int, Entry>  $entries
     * @param  Collection<string, HealthDay>  $health
     */
    private function input(AiYear $review, Collection $entries, Collection $health): string
    {
        $user = $review->user;
        $profile = $user->currentAiProfile();
        $hypotheses = $user->aiHypotheses()->whereIn('status', ['open', 'confirmed', 'refuted'])->orderBy('key')->get();

        $parts = [
            "# Rok {$review->year}",
            "# Fakty (spočítané z databázy)\n\n".$this->facts($entries, $health, $review->year),
        ];

        if ($profile) {
            $parts[] = "# Profil autora (dnešný stav, nie nutne stav v roku {$review->year})\n\n".$profile->content;
        }

        if ($hypotheses->isNotEmpty()) {
            $parts[] = "# Hypotézy z denných behov\n\n".$hypotheses
                ->map(fn (AiHypothesis $h) => "- ({$h->status}) {$h->statement}".($h->evidence ? " — {$h->evidence}" : ''))
                ->implode("\n");
        }

        $parts[] = "# Denník {$review->year}\n\n".$this->journal($entries, $health);

        return implode("\n\n", $parts);
    }

    /**
     * Entries in order, each day's Health summary once, under its last entry.
     *
     * @param  Collection<int, Entry>  $entries
     * @param  Collection<string, HealthDay>  $health
     */
    private function journal(Collection $entries, Collection $health): string
    {
        return $entries
            ->groupBy(fn (Entry $e) => $e->localDate()->toDateString())
            ->map(function (Collection $day, string $date) use ($health) {
                $brief = $health->has($date) ? $this->format->healthBrief($health[$date]) : '';

                return $day->map(fn (Entry $e) => $this->format->entry($e))->implode("\n\n")
                    .($brief !== '' ? "\nApple Health: {$brief}" : '');
            })
            ->implode("\n\n");
    }

    /**
     * @param  Collection<int, Entry>  $entries
     * @param  Collection<string, HealthDay>  $health
     */
    private function facts(Collection $entries, Collection $health, int $year): string
    {
        $days = $entries->groupBy(fn (Entry $e) => $e->localDate()->toDateString());
        $perMonth = $days->keys()->countBy(fn (string $day) => (int) substr($day, 5, 2));
        $places = $entries
            ->filter(fn (Entry $e) => $e->locality_name)
            ->groupBy('locality_name')
            ->map(fn (Collection $at) => $at->map(fn (Entry $e) => $e->localDate()->toDateString())->unique()->count())
            ->sortDesc();

        $lines = [
            sprintf('- Zápiskov %d, dní so zápiskom %d z %d.', $entries->count(), $days->count(), Carbon::create($year)->daysInYear),
            '- Dní so zápiskom po mesiacoch: '.collect(self::MONTHS)
                ->map(fn (string $name, int $month) => "{$name} ".($perMonth[$month] ?? 0))->implode(', ').'.',
        ];

        if ($places->isNotEmpty()) {
            $lines[] = '- Miesta (počet dní): '.$places->take(12)->map(fn (int $n, string $name) => "{$name} {$n}")->implode(', ').'.';
        }

        if ($health->isNotEmpty()) {
            $lines[] = '- Apple Health, priemer na deň po mesiacoch:';
            foreach ($health->groupBy(fn (HealthDay $h) => $h->day->month)->sortKeys() as $month => $group) {
                $sleep = $group->map(fn (HealthDay $h) => $this->asleep($h))->filter();
                $steps = $group->map(fn (HealthDay $h) => $h->data['steps'] ?? null)->filter();
                $workouts = $group->sum(fn (HealthDay $h) => count($h->data['workouts'] ?? []));
                $lines[] = '  - '.self::MONTHS[$month].': '.implode(', ', array_filter([
                    $sleep->isNotEmpty() ? 'spánok '.$this->format->duration((int) round($sleep->avg())) : null,
                    $steps->isNotEmpty() ? number_format($steps->avg(), 0, ',', ' ').' krokov' : null,
                    "tréningov spolu {$workouts}",
                ]));
            }
        }

        return implode("\n", $lines);
    }

    private function answers(AiYear $review): string
    {
        $answers = $review->answers ?? [];

        return "# Tvoje otázky a jeho odpovede (písal ich teraz, po skončení roka)\n\n".collect($review->questions ?? [])
            ->map(fn (array $q) => "- [{$q['id']}] {$q['text']}\n  Odpoveď: ".($answers[$q['id']] ?? '(preskočil)'))
            ->implode("\n");
    }

    /** @return Collection<string, HealthDay> by day */
    private function healthIn(User $user, int $year): Collection
    {
        return $user->healthDays()
            ->whereBetween('day', ["{$year}-01-01", "{$year}-12-31"])
            ->orderBy('day')
            ->get()
            ->keyBy(fn (HealthDay $h) => $h->day->toDateString());
    }

    private function asleep(HealthDay $health): ?int
    {
        return $health->data['sleep']['asleepMin'] ?? $health->data['sleep']['inBedMin'] ?? null;
    }

    /**
     * What the app shows on its Health slide, or null when there is too little.
     *
     * @param  Collection<string, HealthDay>  $health
     * @return array<string, int>|null
     */
    private function healthTotals(Collection $health): ?array
    {
        $nights = $health->map(fn (HealthDay $h) => $this->asleep($h))->filter();
        $steps = $health->sum(fn (HealthDay $h) => $h->data['steps'] ?? 0);
        $workouts = $health->flatMap(fn (HealthDay $h) => $h->data['workouts'] ?? []);

        $totals = array_filter([
            'sleepAvgMin' => $nights->count() >= self::MIN_NIGHTS ? (int) round($nights->avg()) : 0,
            'steps' => (int) $steps,
            'workouts' => $workouts->count(),
            'workoutMin' => (int) $workouts->sum('minutes'),
        ]);

        return $totals ? ['days' => $health->count(), ...$totals] : null;
    }

    /* ------------------------------------------------------------ output --- */

    /**
     * Drops whatever does not hold against the journal: months and days without
     * an entry, a quote nobody wrote, reactions to questions left unanswered.
     *
     * @param  array<string, mixed>  $data
     * @param  Collection<int, Entry>  $entries
     * @return array<string, mixed>
     */
    private function checked(array $data, Collection $entries, AiYear $review): array
    {
        $days = $entries->map(fn (Entry $e) => $e->localDate()->toDateString())->unique()->flip();
        $months = $days->keys()->map(fn (string $day) => (int) substr($day, 5, 2))->unique()->flip();
        $answered = array_filter($review->answers ?? []);
        $filled = fn (string ...$keys) => fn (array $item) => collect($keys)->every(fn ($key) => trim((string) ($item[$key] ?? '')) !== '');

        return [
            'title' => trim($data['title'] ?? ''),
            'opening' => trim($data['opening'] ?? ''),
            'months' => collect($data['months'] ?? [])
                ->filter(fn ($m) => $months->has($m['month'] ?? 0))
                ->unique('month')->sortBy('month')
                ->map(fn ($m) => [...$m, 'mood' => max(1, min(5, (int) $m['mood']))])
                ->values()->all(),
            'chapters' => collect($data['chapters'] ?? [])
                ->filter($filled('title', 'text'))
                ->filter(fn ($c) => $c['from'] >= 1 && $c['to'] <= 12 && $c['from'] <= $c['to'])
                ->values()->all(),
            'themes' => collect($data['themes'] ?? [])->filter($filled('title', 'text'))->values()->all(),
            'people' => collect($data['people'] ?? [])->filter($filled('name', 'text'))->values()->all(),
            'moments' => collect($data['moments'] ?? [])
                ->filter($filled('title', 'text'))
                ->filter(fn ($m) => $days->has($m['day'] ?? ''))
                ->unique('day')->sortBy('day')->values()->all(),
            'quote' => $this->verifiedQuote($data['quote'] ?? [], $entries),
            'patterns' => collect($data['patterns'] ?? [])->filter($filled('text'))->values()->all(),
            'change' => $filled('before', 'after')($data['change'] ?? []) ? $data['change'] : null,
            'answers' => collect($data['answers'] ?? [])
                ->filter($filled('text'))
                ->filter(fn ($a) => isset($answered[$a['id'] ?? '']))
                ->unique('id')->values()->all(),
            'letter' => trim($data['letter'] ?? ''),
            'question' => trim($data['question'] ?? ''),
        ];
    }

    /**
     * The quote with the day it really comes from, or null when no entry
     * contains it word for word.
     *
     * @param  Collection<int, Entry>  $entries
     * @return array{day: string, text: string}|null
     */
    private function verifiedQuote(array $quote, Collection $entries): ?array
    {
        $bare = fn (string $text) => preg_replace('/^[\s„“”"\']+|[\s„“”"\']+$/u', '', $text);
        $plain = fn (string $text) => rtrim(mb_strtolower(preg_replace('/\s+/u', ' ', $bare($text))), '.');
        $needle = $plain($quote['text'] ?? '');

        if ($needle === '') {
            return null;
        }

        $source = $entries
            // The day it claims first: a short sentence may appear on several.
            ->sortByDesc(fn (Entry $e) => $e->localDate()->toDateString() === ($quote['day'] ?? ''))
            ->first(fn (Entry $e) => str_contains($plain($this->format->entry($e)), $needle));

        return $source ? ['day' => $source->localDate()->toDateString(), 'text' => $bare($quote['text'])] : null;
    }

    /* ----------------------------------------------------------- prompts --- */

    private function voice(): string
    {
        return <<<'PROMPT'
        Si spoločník v osobnom denníku jedného človeka (appka Lumen). Píše si ho len pre seba a sám ťa požiadal, aby si s ním prešiel celý uplynulý rok. Píš po slovensky, tykaj mu, rod používaj podľa toho, ako píše on.

        Ako píšeš: konkrétne a jednoducho, ako niekto, kto ten rok naozaj prečítal. Opieraj sa o dni, mená, miesta a drobnosti zo zápiskov. Žiadne motivačné frázy, rady z knihy ani chvála za nič. Keď bol rok ťažký, povedz to; keď bol obyčajný, nerob z neho veľký.

        Pravda: tvrď len to, čo je v zápiskoch. Dohad označ ako dohad. Počty ber výlučne zo sekcie Fakty, iné čísla nepočítaj ani neodhaduj. Ticho v denníku znamená len to, že nepísal, nie že sa nič nedialo. Apple Health sú merané údaje; porovnávaj ich len s jeho vlastnými hodnotami z iných mesiacov.

        Hranice: nediagnostikuj, nemoralizuj, nehraj terapeuta. Vzťahy nehodnoť a netlač do nich ani do tém, ktoré sám necháva bokom; pravidlá v profile majú prednosť. Ak rokom prechádza dlhšia úzkosť alebo vyčerpanie, pomenuj to priamo a pokojne a povedz, že o tom môže s niekým hovoriť.
        PROMPT;
    }

    private function questionsPrompt(): string
    {
        return $this->voice()."\n\n".<<<'PROMPT'
        Teraz rozbor ešte nepíšeš. Prečítaj rok a polož mu 5 otázok (najviac 6), na ktoré odpovie skôr, než rozbor uvidí. Jeho odpovede potom použiješ.

        Zloženie:
        - Dve otázky na pamäť: niečo, na čo sa dá odpovedať spamäti a čo sa dá overiť v denníku (ktorý mesiac bol najťažší, čoho bolo v zápiskoch najviac, kedy sa niečo zlomilo). Rozbor potom porovná spomienku so zápiskami, takže nenaznač, čo v denníku je.
        - Dve otázky, ktoré denník otvoril a nezavrel: konkrétna vec z tohto roka, o ktorej prestal písať alebo ktorej zmysel zo zápiskov nevidno.
        - Jedna otázka o tom, čo si z roka odnáša alebo čo chce nechať za sebou.

        Každá otázka má text (jedna veta, neutrálna, zodpovedateľná pár vetami), why (jedna krátka veta, prečo sa pýtaš; uvidí ju) a options. options vyplň, len keď sa dá odpovedať výberom (napr. mesiace alebo 3 až 5 možností); inak prázdne pole. Otázky majú byť také, aké by nemohol dostať nikto iný.
        PROMPT;
    }

    private function reviewPrompt(): string
    {
        return $this->voice()."\n\n".<<<'PROMPT'
        Napíš rozbor jeho roka. Dostaneš fakty, profil, celý denník a jeho odpovede na otázky, ktoré si mu dal. Číta ho na telefóne, preto krátke odseky. Jednotlivé časti sa nemajú opakovať: čo povieš v kapitole, nehovor znova v témach ani v liste.

        title — pomenovanie roka, 3 až 8 slov, také, aké by sedelo len na tento rok. Bez letopočtu.
        opening — 2 až 3 vety: o čom ten rok bol.
        months — každý mesiac, v ktorom písal: month (1–12), mood (1 ťažký až 5 výborný, tvoj odhad z textu; využi celú škálu, nedávaj všade 3), word (1 až 2 slová, čo mesiac vystihujú), text (jedna veta s niečím konkrétnym).
        chapters — 3 až 5 kapitol, na ktoré sa rok prirodzene delí, v poradí: title, from a to (čísla mesiacov), text (3 až 6 viet).
        themes — 2 až 4 témy, ku ktorým sa vracal: title, text (2 až 4 vety, s dátumami alebo príkladmi).
        people — najviac 5 ľudí, ktorí v zápiskoch naozaj vystupujú: name (tak, ako ich volá on), text (1 až 2 vecné vety, čo spolu zažili). Keď mená nepíše, prázdne pole.
        moments — 4 až 6 dní, ktoré stoja za pripomenutie, aj malých: day (RRRR-MM-DD, deň, keď je zápisok), title (do 6 slov), text (1 až 2 vety).
        quote — jedna jeho veta, ktorá rok vystihuje: day a text presne slovo od slova zo zápisku. Keď taká nie je, prázdne reťazce.
        patterns — 1 až 4 veci, ktoré si pravdepodobne sám nevšimol: text (vzorec alebo súvislosť), evidence (dni alebo údaje, z ktorých to vidno). Len to, čo sa naozaj opakuje.
        change — čím sa líšil začiatok a koniec roka: before (jedna veta), after (jedna veta), text (1 až 2 vety, čo sa medzitým stalo). Keď zmenu nevidno, prázdne reťazce.
        answers — reakcia na každú otázku, na ktorú odpovedal: id otázky a text (2 až 3 vety). Pri otázkach na pamäť porovnaj odpoveď s tým, čo písal vtedy: kde sa zhodujú, kde sa pamäť a denník rozchádzajú. Rozdiel je zaujímavosť, nie chyba. Preskočené otázky vynechaj.
        letter — krátky osobný list na záver, 100 až 180 slov. Nezhŕňaj v ňom to, čo už bolo; povedz to najdôležitejšie, čo z toho roka vidíš, a zohľadni jeho odpovede.
        question — jedna otázka, ktorú si má zobrať do nového roka.
        PROMPT;
    }

    /* ----------------------------------------------------------- schemas --- */

    /** @return array<string, mixed> */
    private function questionsSchema(): array
    {
        return $this->object([
            'questions' => $this->listOf([
                'text' => ['type' => 'string'],
                'why' => ['type' => 'string'],
                'options' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]),
        ]);
    }

    /** @return array<string, mixed> */
    private function reviewSchema(): array
    {
        $string = ['type' => 'string'];
        $month = ['type' => 'integer', 'enum' => range(1, 12)];

        return $this->object([
            'title' => $string,
            'opening' => $string,
            'months' => $this->listOf(['month' => $month, 'mood' => ['type' => 'integer', 'enum' => range(1, 5)], 'word' => $string, 'text' => $string]),
            'chapters' => $this->listOf(['title' => $string, 'from' => $month, 'to' => $month, 'text' => $string]),
            'themes' => $this->listOf(['title' => $string, 'text' => $string]),
            'people' => $this->listOf(['name' => $string, 'text' => $string]),
            'moments' => $this->listOf(['day' => $string, 'title' => $string, 'text' => $string]),
            'quote' => $this->object(['day' => $string, 'text' => $string]),
            'patterns' => $this->listOf(['text' => $string, 'evidence' => $string]),
            'change' => $this->object(['before' => $string, 'after' => $string, 'text' => $string]),
            'answers' => $this->listOf(['id' => $string, 'text' => $string]),
            'letter' => $string,
            'question' => $string,
        ]);
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private function object(array $properties): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => array_keys($properties),
            'properties' => $properties,
        ];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private function listOf(array $properties): array
    {
        return ['type' => 'array', 'items' => $this->object($properties)];
    }
}
