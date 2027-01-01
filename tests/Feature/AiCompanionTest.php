<?php

namespace Tests\Feature;

use App\Models\AiProfile;
use App\Models\User;
use App\Services\Ai\Completion;
use App\Services\Ai\LanguageModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiCompanionTest extends TestCase
{
    use RefreshDatabase;

    private FakeLanguageModel $model;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.anthropic.key' => 'test-key',
            'services.anthropic.users' => ['ja@lumen.test'],
        ]);

        $this->model = new FakeLanguageModel;
        $this->app->instance(LanguageModel::class, $this->model);
    }

    private function user(string $email = 'ja@lumen.test'): User
    {
        $user = User::factory()->create(['email' => $email]);
        $user->aiProfiles()->create(['content' => str_repeat('Profil. ', 50), 'source' => AiProfile::SOURCE_SEED]);

        return $user;
    }

    private function entry(User $user, string $date, string $what): void
    {
        $this->actingAs($user);
        Sanctum::actingAs($user);
        $this->postJson('/api/sync', ['entries' => [[
            'id' => (string) Str::uuid(),
            'updatedAt' => now()->toIso8601String(),
            'date' => $date,
            'text' => $what,
            'templateName' => 'Daily Self',
            'sections' => [['fieldId' => 'what', 'label' => 'Čo som robil...', 'value' => $what]],
        ]]])->assertOk();
    }

    public function test_nightly_run_reads_the_local_day_and_stores_questions(): void
    {
        $user = $this->user();
        // 23:30 in Bratislava is 22:30 UTC — still the 7th for the writer.
        $this->entry($user, '2026-12-07T23:30:00+01:00', 'Učil som sa ucto');
        $this->entry($user, '2026-12-08T09:00:00+01:00', 'Iný deň');

        $this->model->reply([
            'note' => 'Učil sa účtovníctvo.',
            'questions' => [
                ['text' => 'Koľko si spal?', 'why' => 'Overujem spánok.'],
                ['text' => 'Hýbal si sa?', 'why' => 'Pohyb a nálada.'],
                ['text' => 'Tretia?', 'why' => 'x'],
                ['text' => 'Štvrtá navyše', 'why' => 'x'],
            ],
            'insight' => '',
            'hypotheses' => [['key' => 'Spanok Nalada', 'statement' => 'Krátky spánok zhoršuje deň', 'status' => 'open', 'evidence' => '2026-12-07']],
        ]);

        $this->artisan('lumen:ai-day', ['--date' => '2026-12-07'])->assertSuccessful();

        $this->assertStringContainsString('Učil som sa ucto', $this->model->lastUser);
        $this->assertStringNotContainsString('Iný deň', $this->model->lastUser);

        $day = $user->aiDays()->sole();
        $this->assertSame('2026-12-07', $day->day->toDateString());
        $this->assertCount(3, $day->questions);
        $this->assertSame('2026-12-07-1', $day->questions[0]['id']);
        $this->assertNull($day->insight);
        $this->assertSame('spanok-nalada', $user->aiHypotheses()->sole()->key);

        $this->getJson('/api/ai')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('questions.forDay', '2026-12-08')
            ->assertJsonPath('questions.items.0.text', 'Koľko si spal?')
            ->assertJsonCount(0, 'insights');
    }

    public function test_day_without_an_entry_is_skipped_without_calling_the_model(): void
    {
        $this->user();

        $this->artisan('lumen:ai-day', ['--date' => '2026-12-07'])->assertSuccessful();

        $this->assertSame(0, $this->model->calls);
    }

    public function test_scheduled_run_analyzes_yesterday_once_then_skips(): void
    {
        $this->travelTo(Carbon::parse('2026-12-09 10:00', 'Europe/Bratislava'));
        $user = $this->user();
        $this->entry($user, '2026-12-08T22:00:00+01:00', 'Utorok');
        $this->model->reply(['note' => 'n', 'questions' => [], 'insight' => '', 'hypotheses' => []]);

        $this->artisan('lumen:ai-day')->assertSuccessful();
        $this->artisan('lumen:ai-day')->assertSuccessful();

        $this->assertSame(1, $this->model->calls);
        $this->assertSame('2026-12-08', $user->aiDays()->sole()->day->toDateString());
    }

    public function test_health_summaries_are_stored_and_shown_to_the_nightly_run(): void
    {
        $user = $this->user();
        $this->entry($user, '2026-12-07T21:00:00+01:00', 'Pondelok');

        $this->postJson('/api/health', ['days' => [
            ['day' => '2026-12-06', 'steps' => 3000],
            ['day' => '2026-12-07', 'sleep' => ['asleepMin' => 425, 'bedtime' => '23:50', 'wake' => '07:15', 'deepMin' => null],
                'steps' => 8432, 'hrv' => 41, 'workouts' => [['type' => 'running', 'minutes' => 32]], 'bogus' => 'x'],
        ]])->assertOk()->assertJsonPath('stored', 2);

        // Re-sending a day overwrites it: sleep arrives the morning after.
        $this->postJson('/api/health', ['days' => [
            ['day' => '2026-12-07', 'sleep' => ['asleepMin' => 425, 'bedtime' => '23:50', 'wake' => '07:15'],
                'steps' => 9001, 'hrv' => 41, 'workouts' => [['type' => 'running', 'minutes' => 32]]],
        ]])->assertOk();

        $stored = $user->healthDays()->where('day', '2026-12-07')->sole()->data;
        $this->assertSame(9001, $stored['steps']);
        $this->assertArrayNotHasKey('bogus', $stored);
        $this->assertArrayNotHasKey('deepMin', $stored['sleep']);

        $this->getJson('/api/ai')->assertJsonPath('healthLastDay', '2026-12-07');

        $this->model->reply(['note' => 'n', 'questions' => [], 'insight' => '', 'hypotheses' => []]);
        $this->artisan('lumen:ai-day', ['--date' => '2026-12-07'])->assertSuccessful();

        $this->assertStringContainsString('spánok 7 h 5 min (23:50–07:15)', $this->model->lastUser);
        $this->assertStringContainsString('9 001 krokov', $this->model->lastUser);
        $this->assertStringContainsString('tréningy: running 32 min', $this->model->lastUser);
        $this->assertStringContainsString('3 000 krokov', $this->model->lastUser);
    }

    public function test_health_is_refused_for_accounts_without_the_companion(): void
    {
        Sanctum::actingAs($this->user('iny@lumen.test'));

        $this->postJson('/api/health', ['days' => [['day' => '2026-12-07', 'steps' => 1]]])->assertForbidden();
    }

    public function test_health_summaries_are_returned_only_to_their_owner_within_the_asked_days(): void
    {
        $other = $this->user('iny@lumen.test');
        $other->healthDays()->create(['day' => '2026-12-06', 'data' => ['steps' => 7]]);
        $user = $this->user();
        foreach (['2026-12-07' => 300, '2026-12-05' => 100, '2026-12-06' => 200] as $day => $steps) {
            $user->healthDays()->create(['day' => $day, 'data' => ['steps' => $steps]]);
        }

        Sanctum::actingAs($user);
        $this->getJson('/api/health')->assertOk()->assertExactJson(['days' => [
            ['day' => '2026-12-05', 'steps' => 100],
            ['day' => '2026-12-06', 'steps' => 200],
            ['day' => '2026-12-07', 'steps' => 300],
        ]]);
        $this->getJson('/api/health?from=2026-12-06&to=2026-12-06')->assertOk()
            ->assertExactJson(['days' => [['day' => '2026-12-06', 'steps' => 200]]]);
        $this->getJson('/api/health?from=vcera')->assertUnprocessable()->assertJsonValidationErrors('from');
    }

    public function test_health_summaries_need_a_login(): void
    {
        $this->getJson('/api/health')->assertUnauthorized();
    }

    public function test_accounts_not_listed_are_never_analysed(): void
    {
        $other = $this->user('iny@lumen.test');
        $this->entry($other, '2026-12-07T21:00:00+01:00', 'Niečo');

        $this->artisan('lumen:ai-day', ['--date' => '2026-12-07'])->assertSuccessful();

        $this->assertSame(0, $this->model->calls);
        $this->getJson('/api/ai')->assertOk()->assertExactJson(['enabled' => false]);
    }

    public function test_profile_edit_creates_a_new_version(): void
    {
        $user = $this->user();
        Sanctum::actingAs($user);

        $content = trim(str_repeat('Opravený profil. ', 20));
        $this->putJson('/api/ai/profile', ['content' => $content])
            ->assertOk()
            ->assertJsonPath('source', 'user');

        $this->assertSame(2, $user->aiProfiles()->count());
        $this->assertSame($content, $user->currentAiProfile()->content);
    }

    public function test_weekly_rewrite_refuses_a_suspiciously_short_profile(): void
    {
        $user = $this->user();
        $user->aiDays()->create(['day' => now()->subDay()->toDateString(), 'note' => 'n', 'questions' => [], 'model' => 'm']);
        $this->model->replyText('príliš krátke');

        $this->artisan('lumen:ai-week')->assertFailed();
        $this->assertSame(1, $user->aiProfiles()->count());

        $this->model->replyText(str_repeat('Nový profil. ', 60));
        $this->artisan('lumen:ai-week')->assertSuccessful();
        $this->assertSame('weekly', $user->currentAiProfile()->source);
    }
}

class FakeLanguageModel implements LanguageModel
{
    public int $calls = 0;

    public string $lastUser = '';

    private string $next = '{}';

    public function reply(array $data): void
    {
        $this->next = json_encode($data);
    }

    public function replyText(string $text): void
    {
        $this->next = $text;
    }

    public function complete(string $system, string $user, ?array $schema = null, int $maxTokens = 16000, string $effort = 'medium'): Completion
    {
        $this->calls++;
        $this->lastUser = $user;

        return new Completion($this->next, 'fake', 100, 50);
    }
}
