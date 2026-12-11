<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Ai\Companion;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The nightly companion run: reads yesterday's entry and leaves tomorrow's
 * questions. Scheduled at 04:00 so an entry finished after midnight is in.
 */
class AiDay extends Command
{
    protected $signature = 'lumen:ai-day
                            {--date= : Deň RRRR-MM-DD (predvolene včera v Europe/Bratislava)}
                            {--email= : Len pre tento účet}';

    protected $description = 'AI spoločník: vyhodnotí deň a pripraví otázky na ďalší';

    public function handle(Companion $companion): int
    {
        $day = $this->option('date')
            ? Carbon::parse($this->option('date'))->toDateString()
            : now('Europe/Bratislava')->subDay()->toDateString();

        $failed = false;

        // Scheduled runs repeat hourly until the day is done: the entry often
        // reaches the server only the next morning. A day already analyzed is
        // skipped (no API call), unless a date is given explicitly.
        $catchUp = ! $this->option('date');

        $users = $this->users();
        $this->line(sprintf(
            '[%s] deň %s, účtov s AI: %d (db %s, používateľov %d, kľúč %s, AI_USER_EMAILS %d)',
            now('Europe/Bratislava')->format('Y-m-d H:i'), $day, count($users),
            DB::connection()->getDriverName(), User::count(),
            filled(config('services.anthropic.key')) ? 'áno' : 'NIE',
            count(config('services.anthropic.users')),
        ));

        if (count($users) === 0) {
            $this->warn('Žiadny účet s AI — skontroluj ANTHROPIC_API_KEY a AI_USER_EMAILS.');
        }

        foreach ($users as $user) {
            if ($catchUp && $user->aiDays()->where('day', $day)->exists()) {
                $this->line("{$user->email} {$day}: už vyhodnotený.");

                continue;
            }

            try {
                $result = $companion->analyzeDay($user, $day);
            } catch (Throwable $e) {
                // One account failing (rate limit, refusal) must not stop the
                // rest, but the run as a whole should still report failure.
                report($e);
                $this->error("{$user->email} {$day}: {$e->getMessage()}");
                $failed = true;

                continue;
            }

            if (! $result) {
                $this->line(sprintf(
                    '%s %s: preskakujem — profil %s, zápiskov v ten deň %d.',
                    $user->email, $day,
                    $user->currentAiProfile() ? 'áno' : 'NIE',
                    $companion->entriesOn($user, $day)->count(),
                ));

                continue;
            }

            $this->info(sprintf(
                '%s %s: %d otázok%s (%d/%d tokenov)',
                $user->email, $day, count($result->questions),
                $result->insight ? ', insight' : '',
                $result->input_tokens, $result->output_tokens,
            ));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return Collection<int, User> */
    private function users(): Collection
    {
        $emails = $this->option('email')
            ? [strtolower($this->option('email'))]
            : config('services.anthropic.users');

        return User::whereIn('email', $emails)->get()->filter->aiEnabled();
    }
}
