<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Ai\Companion;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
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

        foreach ($this->users() as $user) {
            if ($catchUp && $user->aiDays()->where('day', $day)->exists()) {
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
                $this->line("{$user->email} {$day}: bez zápisku alebo profilu, preskakujem.");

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

    /** @return iterable<User> */
    private function users(): iterable
    {
        $emails = $this->option('email')
            ? [strtolower($this->option('email'))]
            : config('services.anthropic.users');

        return User::whereIn('email', $emails)->get()->filter->aiEnabled();
    }
}
