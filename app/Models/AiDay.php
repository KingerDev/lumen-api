<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiDay extends Model
{
    protected $fillable = ['day', 'note', 'questions', 'insight', 'model', 'input_tokens', 'output_tokens'];

    protected function casts(): array
    {
        return [
            'day' => 'date:Y-m-d',
            'questions' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
