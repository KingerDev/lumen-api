<?php

namespace App\Console\Commands;

use App\Models\AiProfile;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Loads the first profile version — the one written by hand from the whole
 * journal — from a file or from stdin:
 *
 *   php artisan lumen:ai-seed --email=… profil.md
 *   cat profil.md | php artisan lumen:ai-seed --email=…
 */
class AiSeed extends Command
{
    protected $signature = 'lumen:ai-seed
                            {path? : Súbor s profilom v markdowne (inak stdin)}
                            {--email= : Účet}';

    protected $description = 'AI spoločník: nahrá úvodný profil';

    public function handle(): int
    {
        $user = User::where('email', strtolower((string) $this->option('email')))->first();

        if (! $user) {
            $this->error('Účet s týmto e-mailom neexistuje (--email=).');

            return self::FAILURE;
        }

        $path = $this->argument('path');
        $content = trim($path ? (string) @file_get_contents($path) : stream_get_contents(STDIN));

        if (mb_strlen($content) < 200) {
            $this->error('Profil je prázdny alebo príliš krátky.');

            return self::FAILURE;
        }

        $profile = $user->aiProfiles()->create(['content' => $content, 'source' => AiProfile::SOURCE_SEED]);

        $this->info("Profil uložený (verzia {$profile->id}, ".mb_strlen($content).' znakov).');

        if (! $user->aiEnabled()) {
            $this->warn('AI je pre tento účet vypnutá — nastav ANTHROPIC_API_KEY a pridaj e-mail do AI_USER_EMAILS.');
        }

        return self::SUCCESS;
    }
}
