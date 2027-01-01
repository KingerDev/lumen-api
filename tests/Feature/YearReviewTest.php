<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\AiYear;
use App\Models\User;
use App\Services\Ai\Completion;
use App\Services\Ai\LanguageModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class YearReviewTest extends TestCase
{
    use RefreshDatabase;

    private ScriptedLanguageModel $model;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.key' => 'test-key',
            'services.anthropic.users' => ['ja@lumen.test', 'druhy@lumen.test'],
        ]);
        $this->travelTo(Carbon::parse('2027-01-01 10:00', 'Europe/Bratislava'));
        $this->model = new ScriptedLanguageModel;
        $this->app->instance(LanguageModel::class, $this->model);
    }

    private function user(string $email = 'ja@lumen.test'): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->aiProfiles()->create(['content' => 'Profil autora.', 'source' => AiProfile::SOURCE_SEED]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function entry(User $user, string $localDate, string $text, ?string $place = null): void
    {
        $date = Carbon::parse($localDate);
        $user->entries()->create([
            'entry_date' => $date->copy()->utc(),
            'entry_utc_offset' => $date->utcOffset(),
            'text' => $text,
            'locality_name' => $place,
        ]);
    }

    /** One entry on the 5th of every month of 2026. */
    private function year(User $user): void
    {
        foreach (range(1, 12) as $month) {
            $this->entry($user, sprintf('2026-%02d-05T21:00:00+01:00', $month), "Zápisok číslo {$month}.", 'Banská Bystrica');
        }
    }

    private function questions(): array
    {
        return ['questions' => [
            ['text' => 'Ktorý mesiac bol najťažší?', 'why' => 'Porovnám to so zápiskami.', 'options' => ['marec', 'júl']],
            ['text' => 'Ako dopadla tá skúška?', 'why' => 'Prestal si o nej písať.', 'options' => []],
        ]];
    }

    private function review(array $override = []): array
    {
        return [
            'title' => 'Rok, keď sa to pohlo',
            'opening' => 'Bol to rok učenia.',
            'months' => [
                ['month' => 3, 'mood' => 2, 'word' => 'skúšky', 'text' => 'Veľa učenia.'],
                ['month' => 1, 'mood' => 4, 'word' => 'rozbeh', 'text' => 'Nový začiatok.'],
            ],
            'chapters' => [['title' => 'Zima', 'from' => 1, 'to' => 3, 'text' => 'Učenie.'], ['title' => 'Naopak', 'from' => 9, 'to' => 4, 'text' => 'x']],
            'themes' => [['title' => 'Škola', 'text' => 'Stále škola.']],
            'people' => [['name' => 'Jano', 'text' => 'Chodili ste behať.'], ['name' => '', 'text' => 'nikto']],
            'moments' => [
                ['day' => '2026-07-05', 'title' => 'Leto', 'text' => 'Voda.'],
                ['day' => '2026-07-06', 'title' => 'Vymyslený deň', 'text' => 'V ten deň nie je zápisok.'],
            ],
            'quote' => ['day' => '2026-02-05', 'text' => '„zápisok  číslo 4“'],
            'patterns' => [['text' => 'Píšeš piateho.', 'evidence' => 'každý mesiac']],
            'change' => ['before' => '', 'after' => '', 'text' => ''],
            'answers' => [
                ['id' => '2026-1', 'text' => 'Pamäť sedí.'],
                ['id' => '2026-2', 'text' => 'Na toto neodpovedal.'],
            ],
            'letter' => 'Milý ja.',
            'question' => 'Čo ďalej?',
            ...$override,
        ];
    }

    public function test_the_whole_way_from_start_to_a_checked_review(): void
    {
        $user = $this->user();
        $this->year($user);
        // 00:30 on New Year's Day in Bratislava is still 2026 in UTC, and the
        // other way round for the first minutes of 2026.
        $this->entry($user, '2027-01-01T00:30:00+01:00', 'Už nový rok');
        $this->entry($user, '2026-01-01T00:10:00+01:00', 'Polnočný zápisok');
        $user->healthDays()->create(['day' => '2026-03-05', 'data' => ['sleep' => ['asleepMin' => 370], 'steps' => 4200, 'workouts' => [['type' => 'running', 'minutes' => 30]]]]);
        $user->healthDays()->create(['day' => '2025-12-31', 'data' => ['steps' => 99999]]);

        $this->postJson('/api/ai/years/2026')->assertOk()->assertJsonPath('status', 'reading')->assertJsonPath('review', null);
        $this->assertSame(0, $this->model->calls);

        $this->model->then($this->questions());
        $this->artisan('lumen:ai-year')->assertSuccessful();

        $input = $this->model->lastUser;
        $this->assertStringContainsString('Polnočný zápisok', $input);
        $this->assertStringNotContainsString('Už nový rok', $input);
        $this->assertStringContainsString('Zápiskov 13, dní so zápiskom 13 z 365', $input);
        $this->assertStringContainsString('Banská Bystrica 12', $input);
        $this->assertStringContainsString('Apple Health: spánok 6 h 10 min, 4 200 krokov, running 30 min', $input);
        $this->assertStringContainsString('Profil autora.', $input);

        $this->getJson('/api/ai/years')->assertOk()
            ->assertJsonPath('years.0.status', 'questions')
            ->assertJsonPath('years.0.questions.0.id', '2026-1')
            ->assertJsonPath('years.0.questions.0.options', ['marec', 'júl'])
            // One night is no average, and last year's steps are not this year's.
            ->assertJsonPath('years.0.health', ['days' => 1, 'steps' => 4200, 'workouts' => 1, 'workoutMin' => 30]);

        $this->putJson('/api/ai/years/2026/answers', ['answers' => ['2026-1' => ' marec ', '2026-2' => '', 'cudzia' => 'x']])
            ->assertOk()->assertJsonPath('status', 'writing')->assertJsonPath('answers', ['2026-1' => 'marec']);

        $this->model->then($this->review());
        $this->artisan('lumen:ai-year')->assertSuccessful();
        $this->assertStringContainsString("[2026-1] Ktorý mesiac bol najťažší?\n  Odpoveď: marec", $this->model->lastUser);
        $this->assertStringContainsString("[2026-2] Ako dopadla tá skúška?\n  Odpoveď: (preskočil)", $this->model->lastUser);

        $review = $this->getJson('/api/ai/years')->assertJsonPath('years.0.status', 'ready')->json('years.0.review');
        $this->assertSame([1, 3], array_column($review['months'], 'month'));
        $this->assertSame(['Zima'], array_column($review['chapters'], 'title'));
        $this->assertSame(['Jano'], array_column($review['people'], 'name'));
        $this->assertSame(['2026-07-05'], array_column($review['moments'], 'day'));
        // Found in the journal, though on another day than the model said.
        $this->assertSame(['day' => '2026-04-05', 'text' => 'zápisok  číslo 4'], $review['quote']);
        $this->assertNull($review['change']);
        $this->assertSame(['2026-1'], array_column($review['answers'], 'id'));

        // Nothing left to do: the minute-by-minute run must not cost anything.
        $this->artisan('lumen:ai-year')->assertSuccessful();
        $this->assertSame(2, $this->model->calls);
        $this->assertSame(200, $user->aiYears()->sole()->input_tokens);
    }

    public function test_a_quote_nobody_wrote_is_dropped(): void
    {
        $user = $this->user();
        $this->year($user);
        $user->aiYears()->create(['year' => 2026, 'status' => AiYear::WRITING, 'questions' => [], 'answers' => []]);

        $this->model->then($this->review(['quote' => ['day' => '2026-02-05', 'text' => 'Toto som nikdy nenapísal.']]));
        $this->artisan('lumen:ai-year')->assertSuccessful();

        $this->assertNull($user->aiYears()->sole()->review['quote']);
    }

    public function test_questions_can_all_be_skipped_and_answers_changed_later(): void
    {
        $user = $this->user();
        $this->year($user);
        $user->aiYears()->create(['year' => 2026, 'status' => AiYear::QUESTIONS, 'questions' => [['id' => '2026-1', 'text' => 'Q', 'why' => '', 'options' => []]]]);

        $this->putJson('/api/ai/years/2026/answers', ['answers' => []])->assertOk()->assertJsonPath('status', 'writing');
        // While it is being written, the answers are already on their way to the model.
        $this->putJson('/api/ai/years/2026/answers', ['answers' => ['2026-1' => 'neskoro']])->assertConflict();

        $this->model->then($this->review());
        $this->artisan('lumen:ai-year')->assertSuccessful();

        $this->putJson('/api/ai/years/2026/answers', ['answers' => ['2026-1' => 'po novom']])->assertOk()
            ->assertJsonPath('status', 'writing')
            // The old review stays readable until the new one replaces it.
            ->assertJsonPath('review.title', 'Rok, keď sa to pohlo');
    }

    public function test_a_failing_step_is_retried_once_and_then_waits_for_the_writer(): void
    {
        $user = $this->user();
        $this->year($user);
        $this->postJson('/api/ai/years/2026')->assertOk();
        $this->model->thenFail();

        $this->artisan('lumen:ai-year')->assertFailed();
        $this->assertSame(AiYear::READING, $user->aiYears()->sole()->status);
        $this->artisan('lumen:ai-year')->assertFailed();
        $this->assertSame(AiYear::FAILED, $user->aiYears()->sole()->status);
        $this->artisan('lumen:ai-year')->assertSuccessful();
        $this->assertSame(2, $this->model->calls);

        $this->postJson('/api/ai/years/2026')->assertOk()->assertJsonPath('status', 'reading');
        $user->aiYears()->sole()->update(['status' => AiYear::FAILED, 'answers' => []]);
        $this->postJson('/api/ai/years/2026')->assertOk()->assertJsonPath('status', 'writing');
    }

    public function test_a_claimed_review_is_left_alone_until_the_claim_is_stale(): void
    {
        $user = $this->user();
        $this->year($user);
        $user->aiYears()->create(['year' => 2026, 'status' => AiYear::READING, 'claimed_at' => now()->subMinutes(5), 'attempts' => 1]);

        $this->artisan('lumen:ai-year')->assertSuccessful();
        $this->assertSame(0, $this->model->calls);

        $this->travel(40)->minutes();
        $this->model->then($this->questions());
        $this->artisan('lumen:ai-year')->assertSuccessful();
        $this->assertSame(AiYear::QUESTIONS, $user->aiYears()->sole()->status);
    }

    public function test_only_finished_years_with_enough_entries_can_be_reviewed(): void
    {
        $user = $this->user();
        $this->entry($user, '2026-05-05T20:00:00+02:00', 'Jediný');

        $this->postJson('/api/ai/years/2026')->assertUnprocessable();
        $this->postJson('/api/ai/years/2027', [], ['Accept-Language' => 'sk'])->assertUnprocessable()
            ->assertJsonPath('message', 'Tento rok ešte neskončil.');
        $this->assertSame(0, $user->aiYears()->count());
    }

    public function test_capsule_stays_sealed_until_the_next_review(): void
    {
        $user = $this->user();
        $user->aiYears()->create(['year' => 2026, 'status' => AiYear::READY]);
        $user->aiYears()->create(['year' => 2025, 'status' => AiYear::READY]);

        $this->putJson('/api/ai/years/2026/capsule', ['text' => 'Ahoj, budúci ja.'])->assertOk()
            ->assertJsonPath('capsule', ['opensOn' => '2028-01-01', 'text' => null]);
        $this->putJson('/api/ai/years/2025/capsule', ['text' => 'x'])->assertUnprocessable();
        $this->assertStringNotContainsString('budúci', (string) $user->aiYears()->where('year', 2026)->sole()->getRawOriginal('capsule'));

        $this->travelTo(Carbon::parse('2027-12-31 23:59', 'Europe/Bratislava'));
        $this->getJson('/api/ai/years')->assertJsonPath('years.0.capsule.text', null);
        $this->travelTo(Carbon::parse('2028-01-01 00:01', 'Europe/Bratislava'));
        $this->getJson('/api/ai/years')->assertJsonPath('years.0.capsule.text', 'Ahoj, budúci ja.');
    }

    public function test_reviews_belong_to_their_account_and_need_the_companion(): void
    {
        $owner = $this->user();
        $owner->aiYears()->create(['year' => 2026, 'status' => AiYear::QUESTIONS, 'questions' => [['id' => '2026-1', 'text' => 'Q', 'why' => '', 'options' => []]]]);

        $this->user('druhy@lumen.test');
        $this->getJson('/api/ai/years')->assertOk()->assertExactJson(['years' => []]);
        $this->putJson('/api/ai/years/2026/answers', ['answers' => []])->assertNotFound();
        $this->putJson('/api/ai/years/2026/capsule', ['text' => 'x'])->assertNotFound();

        $this->user('bez-ai@lumen.test');
        $this->getJson('/api/ai/years')->assertOk()->assertExactJson(['years' => []]);
        $this->postJson('/api/ai/years/2026')->assertForbidden();
    }

    public function test_a_year_of_health_uploads_does_not_use_up_the_limit_for_starting(): void
    {
        $user = $this->user();
        $this->year($user);

        foreach (range(1, 24) as $i) {
            $this->postJson('/api/health', ['days' => [['day' => '2026-01-'.sprintf('%02d', $i), 'steps' => 1]]])->assertOk();
        }

        $this->postJson('/api/ai/years/2026')->assertOk();
    }
}

class ScriptedLanguageModel implements LanguageModel
{
    public int $calls = 0;

    public string $lastUser = '';

    private ?string $next = null;

    public function then(array $data): void
    {
        $this->next = json_encode($data);
    }

    public function thenFail(): void
    {
        $this->next = null;
    }

    public function complete(string $system, string $user, ?array $schema = null, int $maxTokens = 16000, string $effort = 'medium'): Completion
    {
        $this->calls++;
        $this->lastUser = $user;

        return new Completion($this->next ?? throw new RuntimeException('Model je preťažený.'), 'fake', 100, 50);
    }
}
