<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiProfile extends Model
{
    public const SOURCE_SEED = 'seed';

    public const SOURCE_WEEKLY = 'weekly';

    public const SOURCE_USER = 'user';

    protected $fillable = ['content', 'source'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
