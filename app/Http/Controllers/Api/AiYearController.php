<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiYear;
use App\Models\User;
use App\Services\Ai\YearReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Yearly reviews. Nothing here talks to the model: starting one or answering
 * its questions only queues the next step, which lumen:ai-year runs within a
 * minute. The app polls index() meanwhile.
 */
class AiYearController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'years' => $user->aiEnabled()
                ? $user->aiYears()->orderByDesc('year')->get()->map(fn (AiYear $y) => $this->payload($y))
                : [],
        ]);
    }

    /** Starts the review of a finished year, or retries the step that failed. */
    public function start(Request $request, YearReview $reviews, int $year): JsonResponse
    {
        $user = $this->companionUser($request);
        abort_if($year > AiYear::lastFinished(), 422, __('ai.year_not_over'));

        $review = $user->aiYears()->where('year', $year)->first();

        if (! $review) {
            abort_if(
                $reviews->entriesIn($user, $year)->count() < YearReview::MIN_ENTRIES,
                422,
                __('ai.year_too_short'),
            );
            // createOrFirst: a double tap must not end in a unique-key error.
            $review = $user->aiYears()->createOrFirst(['year' => $year], ['status' => AiYear::READING]);
        } elseif ($review->status === AiYear::FAILED) {
            $review->enqueue($review->answers === null ? AiYear::READING : AiYear::WRITING);
        }

        return response()->json($this->payload($review));
    }

    /** Takes the answers (any of them may be missing) and queues the writing. */
    public function answer(Request $request, int $year): JsonResponse
    {
        $review = $this->companionUser($request)->aiYears()->where('year', $year)->firstOrFail();

        $validated = $request->validate([
            'answers' => ['present', 'array', 'max:20'],
            'answers.*' => ['nullable', 'string', 'max:4000'],
        ]);

        abort_if(
            in_array($review->status, AiYear::PENDING, true) || ! $review->questions,
            409,
            __('ai.year_busy'),
        );

        $known = Arr::only($validated['answers'], array_column($review->questions, 'id'));
        $review->answers = array_filter(array_map(fn ($a) => trim((string) $a), $known), fn ($a) => $a !== '');
        $review->enqueue(AiYear::WRITING);

        return response()->json($this->payload($review));
    }

    /** Seals a note to oneself until the next review; writing again replaces it. */
    public function capsule(Request $request, int $year): JsonResponse
    {
        $review = $this->companionUser($request)->aiYears()->where('year', $year)->firstOrFail();

        abort_unless(
            $year === AiYear::lastFinished(),
            422,
            __('ai.capsule_last_year_only'),
        );

        $validated = $request->validate(['text' => ['required', 'string', 'max:10000']]);
        $review->update(['capsule' => $validated['text']]);

        return response()->json($this->payload($review));
    }

    private function companionUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->aiEnabled(), 403, __('ai.off'));

        return $user;
    }

    private function payload(AiYear $review): array
    {
        $opensOn = $review->capsuleOpensOn();

        return [
            'year' => $review->year,
            'status' => $review->status,
            'questions' => $review->questions ?? [],
            'answers' => (object) ($review->answers ?? []),
            'review' => $review->review,
            'health' => $review->health,
            'capsule' => $review->capsule === null ? null : [
                'opensOn' => $opensOn->toDateString(),
                // Sealed means sealed: the text stays on the server until then.
                'text' => $opensOn->isPast() ? $review->capsule : null,
            ],
        ];
    }
}
