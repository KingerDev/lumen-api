<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One yearly review and where it stands. `reading` and `writing` are waiting
 * for (or in the middle of) a model run that the scheduler picks up;
 * `questions` waits for the writer.
 */
class AiYear extends Model
{
    public const READING = 'reading';

    public const QUESTIONS = 'questions';

    public const WRITING = 'writing';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** The states in which the server owes the writer something. */
    public const PENDING = [self::READING, self::WRITING];

    protected $fillable = [
        'year', 'status', 'questions', 'answers', 'review', 'health', 'capsule',
        'claimed_at', 'attempts', 'model', 'input_tokens', 'output_tokens',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'questions' => 'array',
            'answers' => 'array',
            'review' => 'array',
            'health' => 'array',
            // A private letter; only its writer ever needs to read it.
            'capsule' => 'encrypted',
            'claimed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The newest year that is over, on the writer's calendar. */
    public static function lastFinished(): int
    {
        return now('Europe/Bratislava')->year - 1;
    }

    /** Queues a model run: a fresh claim and a fresh count of attempts. */
    public function enqueue(string $status): void
    {
        $this->fill(['status' => $status, 'claimed_at' => null, 'attempts' => 0])->save();
    }

    /**
     * The day the capsule opens: with the *next* year's review. A note written
     * in January 2027 under the 2026 review opens on 1 January 2028.
     */
    public function capsuleOpensOn(): Carbon
    {
        return Carbon::create($this->year + 2, 1, 1, 0, 0, 0, 'Europe/Bratislava');
    }
}
