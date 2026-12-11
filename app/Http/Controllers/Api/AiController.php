<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiDay;
use App\Models\AiProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What the app shows of the AI companion: today's questions, past insights and
 * the profile — which the writer can read and correct.
 */
class AiController extends Controller
{
    private const INSIGHTS = 30;

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->aiEnabled()) {
            return response()->json(['enabled' => false]);
        }

        $profile = $user->currentAiProfile();
        $latest = $user->aiDays()->orderByDesc('day')->first();

        return response()->json([
            'enabled' => true,
            'profile' => $profile ? $this->profilePayload($profile) : null,
            // Questions written the night after `day` are meant for the day after it.
            'questions' => $latest && $latest->questions ? [
                'forDay' => $latest->day->copy()->addDay()->toDateString(),
                'items' => $latest->questions,
            ] : null,
            'insights' => $user->aiDays()
                ->whereNotNull('insight')
                ->orderByDesc('day')
                ->limit(self::INSIGHTS)
                ->get()
                ->map(fn (AiDay $d) => ['day' => $d->day->toDateString(), 'text' => $d->insight]),
            // Newest Apple Health day the server has, so the app can show that it arrives.
            'healthLastDay' => $user->healthDays()->max('day'),
        ]);
    }

    /** A hand edit is a new version: the weekly rewrite treats it as truth. */
    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->aiEnabled(), 403, 'AI spoločník nie je pre tento účet zapnutý.');

        $validated = $request->validate([
            'content' => ['required', 'string', 'min:200', 'max:100000'],
        ]);

        $current = $user->currentAiProfile();

        if ($current && $current->content === $validated['content']) {
            return response()->json($this->profilePayload($current));
        }

        $profile = $user->aiProfiles()->create([
            'content' => $validated['content'],
            'source' => AiProfile::SOURCE_USER,
        ]);

        return response()->json($this->profilePayload($profile));
    }

    private function profilePayload(AiProfile $profile): array
    {
        return [
            'content' => $profile->content,
            'source' => $profile->source,
            'updatedAt' => $profile->created_at->toIso8601String(),
        ];
    }
}
