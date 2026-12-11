<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One day of Apple Health, summarized on the phone. `data` holds only what
 * the AI companion reads: sleep (the night that ended that morning), steps,
 * active energy, resting heart rate, HRV and workouts. Any field may be absent.
 */
class HealthDay extends Model
{
    protected $fillable = ['day', 'data'];

    protected function casts(): array
    {
        return [
            'day' => 'date:Y-m-d',
            'data' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
