<?php

namespace App\Providers;

use App\Services\Ai\AnthropicLanguageModel;
use App\Services\Ai\LanguageModel;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(LanguageModel::class, function () {
            $key = config('services.anthropic.key');

            if (! $key) {
                throw new RuntimeException('ANTHROPIC_API_KEY nie je nastavený.');
            }

            return new AnthropicLanguageModel($key, config('services.anthropic.model'));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
