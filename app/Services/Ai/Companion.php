<?php

namespace App\Services\Ai;

use App\Models\AiDay;
use App\Models\AiHypothesis;
use App\Models\AiProfile;
use App\Models\Entry;
use App\Models\HealthDay;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The journal's AI companion.
 *
 * Nightly it reads the day's entry against the writer's profile and recent
 * notes, leaves itself a short note, asks tomorrow's questions and — only when
 * it actually found something — writes an insight. Weekly it folds those notes
 * back into the profile.
 *
 * The profile is the long-term memory; per-day notes are the short-term one.
 * Rewriting the profile daily would let small misreadings compound, so it only
 * moves once a week and the writer can correct it in between.
 */
class Companion
{
    /** How many earlier day notes the nightly run sees. */
    private const RECENT_NOTES = 14;

    /** Days of Apple Health shown with the entry, so trends are visible. */
    private const HEALTH_DAYS = 7;

    private const MAX_QUESTIONS = 3;

    public function __construct(private LanguageModel $model) {}

    /**
     * Analyses one local calendar day. Returns null when nothing was written
     * that day — no entry, no questions; silence is a fine answer.
     */
    public function analyzeDay(User $user, string $day): ?AiDay
    {
        $profile = $user->currentAiProfile();
        $entries = $this->entriesOn($user, $day);

        if (! $profile || $entries->isEmpty()) {
            return null;
        }

        $previous = $user->aiDays()->where('day', '<', $day)->orderByDesc('day')->limit(self::RECENT_NOTES)->get();
        $hypotheses = $user->aiHypotheses()->whereIn('status', ['open'])->orderBy('key')->get();

        $health = $user->healthDays()
            ->whereBetween('day', [Carbon::parse($day)->subDays(self::HEALTH_DAYS - 1)->toDateString(), $day])
            ->orderBy('day')
            ->get();

        $completion = $this->model->complete(
            system: $this->dailySystemPrompt(),
            user: $this->dailyInput($profile, $previous, $hypotheses, $entries, $day, $health),
            schema: $this->dailySchema(),
        );

        $data = $completion->json();

        return DB::transaction(function () use ($user, $day, $data, $completion) {
            $questions = collect($data['questions'] ?? [])
                ->filter(fn ($q) => trim($q['text'] ?? '') !== '')
                ->take(self::MAX_QUESTIONS)
                ->values()
                ->map(fn ($q, $i) => [
                    'id' => "{$day}-".($i + 1),
                    'text' => trim($q['text']),
                    'why' => trim($q['why'] ?? ''),
                ])
                ->all();

            foreach ($data['hypotheses'] ?? [] as $h) {
                $this->applyHypothesis($user, $h);
            }

            return $user->aiDays()->updateOrCreate(['day' => $day], [
                'note' => trim($data['note'] ?? ''),
                'questions' => $questions,
                'insight' => trim($data['insight'] ?? '') ?: null,
                'model' => $completion->model,
                'input_tokens' => $completion->inputTokens,
                'output_tokens' => $completion->outputTokens,
            ]);
        });
    }

    /** Folds the last week of notes into a new profile version. */
    public function rewriteProfile(User $user): ?AiProfile
    {
        $profile = $user->currentAiProfile();

        if (! $profile) {
            return null;
        }

        $notes = $user->aiDays()
            ->where('day', '>=', now()->subDays(7)->toDateString())
            ->orderBy('day')
            ->get();

        if ($notes->isEmpty()) {
            return null;
        }

        $hypotheses = $user->aiHypotheses()->orderBy('key')->get();

        $completion = $this->model->complete(
            system: $this->weeklySystemPrompt(),
            user: $this->weeklyInput($profile, $notes, $hypotheses),
        );

        if (mb_strlen($completion->text) < 500) {
            // A truncated or confused rewrite must never replace years of
            // context; keep the old version and let the next run try again.
            throw new \RuntimeException('Prepis profilu je podozrivo krátky, neukladám ho.');
        }

        return $user->aiProfiles()->create([
            'content' => $completion->text,
            'source' => AiProfile::SOURCE_WEEKLY,
        ]);
    }

    /**
     * The entries whose *local* date is $day. entry_date is a UTC instant, so
     * a 23:30 entry in Bratislava sits on the previous UTC day — filter on
     * the wall-clock date the writer saw instead.
     *
     * @return Collection<int, Entry>
     */
    public function entriesOn(User $user, string $day): Collection
    {
        $date = Carbon::parse($day);

        return $user->entries()
            ->whereBetween('entry_date', [$date->copy()->subDay(), $date->copy()->addDays(2)])
            ->orderBy('entry_date')
            ->get()
            ->filter(fn (Entry $entry) => $entry->localDate()->toDateString() === $day)
            ->values();
    }

    private function applyHypothesis(User $user, array $h): void
    {
        $key = substr(preg_replace('/[^a-z0-9-]+/', '-', strtolower(trim($h['key'] ?? ''))), 0, 64);

        if ($key === '' || trim($h['statement'] ?? '') === '') {
            return;
        }

        $user->aiHypotheses()->updateOrCreate(['key' => $key], [
            'statement' => trim($h['statement']),
            'status' => in_array($h['status'] ?? '', AiHypothesis::STATUSES, true) ? $h['status'] : 'open',
            'evidence' => trim($h['evidence'] ?? '') ?: null,
        ]);
    }

    private function formatEntry(Entry $entry): string
    {
        $local = $entry->localDate();
        $lines = ['### '.$local->format('Y-m-d H:i').($entry->template_name ? " ({$entry->template_name})" : '')];

        if ($entry->place_name || $entry->locality_name) {
            $lines[] = 'Miesto: '.($entry->locality_name ?: $entry->place_name);
        }

        $sections = collect($entry->sections ?? [])->filter(fn ($s) => trim($s['value'] ?? '') !== '');

        if ($sections->isNotEmpty()) {
            foreach ($sections as $s) {
                $lines[] = "- {$s['label']}: ".trim($s['value']);
            }
        } elseif (trim($entry->text) !== '') {
            // Templated entries mirror their sections into text; free-form ones
            // have only text.
            $lines[] = trim($entry->text);
        }

        return implode("\n", $lines);
    }

    private function dailySystemPrompt(): string
    {
        return <<<'PROMPT'
        Si tichý spoločník v osobnom denníku jedného človeka. Denník (appka Lumen) píše každý večer, používa ho len on a sám ťa sem pridal, aby mu jeho zápisky dávali viac. Píš po slovensky, tykaj mu.

        Každú noc dostaneš: jeho profil (dlhodobá pamäť), tvoje poznámky z posledných dní, otvorené hypotézy, otázky, ktoré si mu dal na dnes, a dnešný zápisok. Odpovede na tvoje otázky nájdeš v zápisku ako polia s rovnakým textom ako otázka. Prázdne alebo chýbajúce pole = preskočil; aj to je informácia, ale nevyčítaj mu to.

        Vráť:

        note — 2 až 4 vety pre seba na budúce dni: čo sa stalo, energia a nálada podľa toho, čo napísal, čo je nové alebo iné než zvyčajne, čo odpovedal. Fakty z textu, nie hodnotenie.

        questions — otázky na zajtrajší večer. Zvyčajne 1, najviac 3; keď nie je čo sa pýtať, pokojne žiadna. Každá má text (krátka, po slovensky, zodpovedateľná jednou vetou alebo číslom) a why (jedna krátka veta, prečo sa pýtaš — on to uvidí; keď vie, na čo to je, odpovie). Väčšinou vecné otázky (spánok, pohyb, ľudia, jedno rozhodnutie, ako dopadlo niečo, čo spomínal). Občas, keď na to je dôvod, jedna otázka na zamyslenie. Otázky slúžia na overenie hypotéz alebo dotiahnutie otvoreného vlákna z predchádzajúcich dní. Formuluj neutrálne, nenaväduj k odpovedi. Neopakuj tú istú otázku, ktorú preskočil, skôr ako o pár dní.

        insight — len keď si naozaj na niečo prišiel: vzorec cez viac dní, súvislosť, zmena oproti minulosti, potvrdená alebo vyvrátená hypotéza. 1 až 3 vety, konkrétne, s odkazom na dni. Väčšinu dní nechaj prázdny reťazec. Radšej nič ako všeobecná fráza alebo rada z knihy.

        hypotheses — len zmeny: nová hypotéza, posun dôkazov alebo zmena stavu (open, confirmed, refuted, dropped). key je krátky stabilný slug (napr. spanok-nalada); pri existujúcej použi jej key. Ak zatiaľ žiadne hypotézy nemáš, založ ich z tabuľky v profile. Potvrdená alebo vyvrátená až po niekoľkých dňoch zhodných dát, nie po jednom.

        Ak je v podkladoch sekcia Apple Health, sú to merané fakty z jeho telefónu a hodiniek (spánok, kroky, tréningy, pokojový tep, HRV). Na to, čo v nich je, sa nepýtaj; použi ich pri hypotézach a súvislostiach so zápiskami (napr. spánok a nálada, pohyb a energia). Tep a HRV porovnávaj len s jeho vlastnými hodnotami z ostatných dní, nie s normami. Keď údaje chýbajú, neznamená to nič.

        Hranice: nemoralizuj (sladké, nákupy, mobil), nediagnostikuj, nehraj terapeuta. Do vzťahu so Sandrou ani do tém, ktoré sám nechce rozpisovať, netlač. Ak sa niekoľko dní za sebou objavuje úzkosť, vyčerpanie alebo „bojujem sám so sebou“, povedz to v insight priamo a jednoducho a spýtaj sa, či o tom chce s niekým hovoriť. Pravidlá v profile (sekcia „Ako píše a ako sa ho pýtať“) majú prednosť.
        PROMPT;
    }

    private function dailyInput(AiProfile $profile, Collection $previous, Collection $hypotheses, Collection $entries, string $day, Collection $health): string
    {
        $parts = ["# Profil\n\n".$profile->content];

        $parts[] = "# Tvoje poznámky z posledných dní\n\n".($previous->isEmpty()
            ? '(zatiaľ žiadne)'
            : $previous->sortBy('day')->map(fn (AiDay $d) => '- '.$d->day->toDateString().': '.$d->note
                .($d->insight ? "\n  Insight: {$d->insight}" : ''))->implode("\n"));

        $parts[] = "# Otvorené hypotézy\n\n".($hypotheses->isEmpty()
            ? '(zatiaľ žiadne — založ ich z profilu)'
            : $hypotheses->map(fn (AiHypothesis $h) => "- [{$h->key}] {$h->statement}".($h->evidence ? " — dôkazy: {$h->evidence}" : ''))->implode("\n"));

        $asked = $previous->first(fn (AiDay $d) => $d->day->toDateString() === Carbon::parse($day)->subDay()->toDateString());
        $parts[] = "# Otázky, ktoré si mu dal na dnes\n\n".(empty($asked?->questions)
            ? '(žiadne)'
            : collect($asked->questions)->map(fn ($q) => "- {$q['text']} (prečo: {$q['why']})")->implode("\n"));

        $parts[] = "# Dnešný zápisok ({$day}, ".Carbon::parse($day)->locale('sk')->dayName.")\n\n"
            .$entries->map(fn (Entry $e) => $this->formatEntry($e))->implode("\n\n");

        if ($health->isNotEmpty()) {
            $parts[] = "# Apple Health (posledné dni; spánok = noc, ktorá skončila ráno toho dňa)\n\n"
                .$health->map(fn (HealthDay $h) => $this->formatHealth($h))->implode("\n");
        }

        return implode("\n\n", $parts);
    }

    private function formatHealth(HealthDay $health): string
    {
        $d = $health->data;
        $duration = fn (int $min) => intdiv($min, 60).' h '.($min % 60).' min';
        $bits = [];

        if ($sleep = $d['sleep'] ?? null) {
            $detail = array_filter([
                isset($sleep['bedtime'], $sleep['wake']) ? "{$sleep['bedtime']}–{$sleep['wake']}" : null,
                isset($sleep['deepMin']) ? 'hlboký '.$duration($sleep['deepMin']) : null,
                isset($sleep['remMin']) ? 'REM '.$duration($sleep['remMin']) : null,
                isset($sleep['awakeMin']) ? 'hore '.$sleep['awakeMin'].' min' : null,
            ]);
            $total = $sleep['asleepMin'] ?? $sleep['inBedMin'] ?? null;
            if ($total !== null) {
                $bits[] = 'spánok '.$duration($total).($detail ? ' ('.implode(', ', $detail).')' : '');
            }
        }

        if (isset($d['steps'])) {
            $bits[] = number_format($d['steps'], 0, ',', ' ').' krokov';
        }
        if (isset($d['activeKcal'])) {
            $bits[] = "aktívne {$d['activeKcal']} kcal";
        }
        if (isset($d['restingHr'])) {
            $bits[] = "pokojový tep {$d['restingHr']}";
        }
        if (isset($d['hrv'])) {
            $bits[] = "HRV {$d['hrv']} ms";
        }
        if (! empty($d['workouts'])) {
            $bits[] = 'tréningy: '.collect($d['workouts'])->map(fn ($w) => "{$w['type']} {$w['minutes']} min")->implode(', ');
        }

        $day = $health->day->toDateString().' ('.$health->day->locale('sk')->dayName.')';

        return "- {$day}: ".($bits ? implode(', ', $bits) : 'bez údajov');
    }

    /** @return array<string, mixed> */
    private function dailySchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['note', 'questions', 'insight', 'hypotheses'],
            'properties' => [
                'note' => ['type' => 'string'],
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['text', 'why'],
                        'properties' => [
                            'text' => ['type' => 'string'],
                            'why' => ['type' => 'string'],
                        ],
                    ],
                ],
                'insight' => ['type' => 'string'],
                'hypotheses' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['key', 'statement', 'status', 'evidence'],
                        'properties' => [
                            'key' => ['type' => 'string'],
                            'statement' => ['type' => 'string'],
                            'status' => ['type' => 'string', 'enum' => AiHypothesis::STATUSES],
                            'evidence' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function weeklySystemPrompt(): string
    {
        return <<<'PROMPT'
        Udržiavaš profil autora osobného denníka (appka Lumen). Profil je dlhodobá pamäť, z ktorej každú noc vychádzajú otázky a insighty. Dostaneš aktuálny profil, tvoje denné poznámky za posledný týždeň a stav hypotéz. Vráť celý nový profil v markdowne — nič pred ním ani za ním.

        Pravidlá:
        - Zachovaj štruktúru a nadpisy. Hlavička: „# Profil autora denníka“ a riadok s dnešným dátumom aktualizácie.
        - Čo v profile je, ber ako pravdu — autor ho mohol ručne opraviť. Nič neodstraňuj ani neprepisuj len preto, že to tento týždeň nevidíš; mení sa to, čo poznámky naozaj vyvracajú.
        - Prepíš sekciu „Aktuálny stav“ podľa týždňa. Do vzorcov pridaj len to, čo sa opakuje viackrát, s dátumami ako dôkazom.
        - Tabuľku hypotéz zosúlaď s dodaným stavom hypotéz (key, stav, dôkazy).
        - Dátumy vždy RRRR-MM-DD. Žiadne presné adresy, čísla účtov ani iné citlivé údaje.
        - Neinterpretuj nad rámec textu, nediagnostikuj, odlišuj fakt od dohadu (označ „(dohad)“).
        - Profil má ostať prehľadný: radšej zhusti staré veci, ako by mal rásť donekonečna.
        PROMPT;
    }

    private function weeklyInput(AiProfile $profile, Collection $notes, Collection $hypotheses): string
    {
        return implode("\n\n", [
            "# Dnešný dátum\n\n".now()->toDateString(),
            "# Aktuálny profil\n\n".$profile->content,
            "# Denné poznámky za týždeň\n\n".$notes->map(fn (AiDay $d) => '- '.$d->day->toDateString().': '.$d->note
                .($d->insight ? "\n  Insight: {$d->insight}" : ''))->implode("\n"),
            "# Hypotézy\n\n".($hypotheses->isEmpty()
                ? '(žiadne)'
                : $hypotheses->map(fn (AiHypothesis $h) => "- [{$h->key}] ({$h->status}) {$h->statement}".($h->evidence ? " — {$h->evidence}" : ''))->implode("\n")),
        ]);
    }
}
