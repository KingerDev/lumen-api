<?php

namespace App\Console\Commands;

use App\Models\AiYear;
use App\Services\Ai\YearReview;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Picks up yearly reviews the app has asked for. Reading a whole year takes the
 * model minutes — far longer than a request from a phone may hang — and there
 * is no queue worker on the server, so the scheduler looks every minute. With
 * nothing to do it stays silent.
 */
class AiYearRun extends Command
{
    /** A claim older than this belongs to a run that died (deploy, restart). */
    private const STALE_MINUTES = 30;

    /** Each attempt reads the whole year for real money. */
    private const MAX_ATTEMPTS = 2;

    protected $signature = 'lumen:ai-year';

    protected $description = 'AI spoločník: pripraví otázky a rozbor pre vyžiadané ročné súhrny';

    public function handle(YearReview $reviews): int
    {
        $failed = false;

        foreach ($this->waiting()->pluck('id') as $id) {
            // The claim is one conditional UPDATE, so two overlapping runs can
            // never both pay for the same review.
            $claimed = $this->waiting()->whereKey($id)
                ->update(['claimed_at' => now(), 'attempts' => DB::raw('attempts + 1')]);

            if (! $claimed) {
                continue;
            }

            $review = AiYear::with('user')->find($id);
            $label = "{$review->user->email} {$review->year} ({$review->status})";

            if ($review->attempts > self::MAX_ATTEMPTS || ! $review->user->aiEnabled()) {
                $review->update(['status' => AiYear::FAILED, 'claimed_at' => null]);
                $this->error("{$label}: vzdávam to.");
                $failed = true;

                continue;
            }

            try {
                $reviews->advance($review);
                $this->info("{$label}: hotovo ({$review->input_tokens}/{$review->output_tokens} tokenov spolu).");
            } catch (Throwable $e) {
                report($e);
                $this->error("{$label}: {$e->getMessage()}");
                $failed = true;

                $review->refresh()->update([
                    'claimed_at' => null,
                    ...($review->attempts >= self::MAX_ATTEMPTS ? ['status' => AiYear::FAILED] : []),
                ]);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return Builder<AiYear> */
    private function waiting(): Builder
    {
        return AiYear::query()
            ->whereIn('status', AiYear::PENDING)
            ->where(fn (Builder $query) => $query
                ->whereNull('claimed_at')
                ->orWhere('claimed_at', '<', now()->subMinutes(self::STALE_MINUTES)));
    }
}
