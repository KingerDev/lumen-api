<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HealthDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Apple Health summaries for the AI companion. HealthKit lives only on the
 * phone, so the app pushes a rolling week of daily summaries after each sync.
 * Stored only for accounts with the companion on. Read by the companion and,
 * through index(), by the account's own clients.
 */
class HealthController extends Controller
{
    /** Stored daily summaries, oldest first; both bounds are inclusive local days. */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
        ]);

        $days = $request->user()->healthDays()
            ->when($validated['from'] ?? null, fn ($query, $from) => $query->where('day', '>=', $from))
            ->when($validated['to'] ?? null, fn ($query, $to) => $query->where('day', '<=', $to))
            ->orderBy('day')
            ->get();

        return response()->json(['days' => $days->map(fn (HealthDay $d) => ['day' => $d->day->toDateString(), ...$d->data])]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->aiEnabled(), 403, 'AI spoločník nie je zapnutý.');

        $validated = $request->validate([
            'days' => ['required', 'array', 'max:31'],
            'days.*.day' => ['required', 'date_format:Y-m-d', 'distinct'],
            'days.*.sleep' => ['nullable', 'array'],
            'days.*.sleep.asleepMin' => ['nullable', 'integer', 'between:0,1440'],
            'days.*.sleep.inBedMin' => ['nullable', 'integer', 'between:0,1440'],
            'days.*.sleep.deepMin' => ['nullable', 'integer', 'between:0,1440'],
            'days.*.sleep.remMin' => ['nullable', 'integer', 'between:0,1440'],
            'days.*.sleep.awakeMin' => ['nullable', 'integer', 'between:0,1440'],
            'days.*.sleep.bedtime' => ['nullable', 'date_format:H:i'],
            'days.*.sleep.wake' => ['nullable', 'date_format:H:i'],
            'days.*.steps' => ['nullable', 'integer', 'between:0,200000'],
            'days.*.activeKcal' => ['nullable', 'integer', 'between:0,20000'],
            'days.*.restingHr' => ['nullable', 'integer', 'between:20,250'],
            'days.*.hrv' => ['nullable', 'integer', 'between:1,500'],
            'days.*.workouts' => ['nullable', 'array', 'max:20'],
            'days.*.workouts.*.type' => ['required', 'string', 'max:64'],
            'days.*.workouts.*.minutes' => ['required', 'integer', 'between:0,1440'],
            'days.*.workouts.*.kcal' => ['nullable', 'integer', 'between:0,20000'],
        ]);

        $user = $request->user();

        foreach ($validated['days'] as $day) {
            $user->healthDays()->updateOrCreate(['day' => $day['day']], ['data' => $this->summary($day)]);
        }

        return response()->json(['stored' => count($validated['days'])]);
    }

    /** Only the known fields, with empty ones dropped. */
    private function summary(array $day): array
    {
        $filled = fn (array $values) => array_filter($values, fn ($v) => $v !== null && $v !== []);

        return $filled([
            'sleep' => $filled(Arr::only($day['sleep'] ?? [], ['asleepMin', 'inBedMin', 'deepMin', 'remMin', 'awakeMin', 'bedtime', 'wake'])),
            'steps' => $day['steps'] ?? null,
            'activeKcal' => $day['activeKcal'] ?? null,
            'restingHr' => $day['restingHr'] ?? null,
            'hrv' => $day['hrv'] ?? null,
            'workouts' => array_map(
                fn (array $w) => $filled(Arr::only($w, ['type', 'minutes', 'kcal'])),
                $day['workouts'] ?? [],
            ),
        ]);
    }
}
