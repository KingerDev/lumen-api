<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiHypothesis extends Model
{
    public const STATUSES = ['open', 'confirmed', 'refuted', 'dropped'];

    protected $table = 'ai_hypotheses';

    protected $fillable = ['key', 'statement', 'status', 'evidence'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
