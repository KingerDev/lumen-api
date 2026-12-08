<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Ai\Companion;
use Illuminate\Console\Command;
use Throwable;

/** Weekly: folds the last seven day notes back into the profile. */
class AiWeek extends Command
{
    protected $signature = 'lumen:ai-week {--email= : Len pre tento účet}';

    protected $description = 'AI spoločník: týždenný prepis profilu';

    public function handle(Companion $companion): int
    {
        $emails = $this->option('email') ? [strtolower($this->option('email'))] : config('services.anthropic.users');
        $failed = false;

        foreach (User::whereIn('email', $emails)->get()->filter->aiEnabled() as $user) {
            try {
                $profile = $companion->rewriteProfile($user);
            } catch (Throwable $e) {
                report($e);
                $this->error("{$user->email}: {$e->getMessage()}");
                $failed = true;

                continue;
            }

            $this->line($profile
                ? "{$user->email}: nový profil (verzia {$profile->id}, ".mb_strlen($profile->content).' znakov)'
                : "{$user->email}: žiadne nové poznámky, profil ostáva.");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
