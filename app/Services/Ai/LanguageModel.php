<?php

namespace App\Services\Ai;

/**
 * The one thing the companion needs from a model: a system prompt and a user
 * message in, text (optionally schema-constrained JSON) out. An interface so
 * tests can swap in a fake and never spend real money.
 */
interface LanguageModel
{
    /**
     * @param  array<string, mixed>|null  $schema  JSON Schema the reply must match, or null for free text
     * @param  'low'|'medium'|'high'  $effort  how hard the model thinks before it answers
     */
    public function complete(string $system, string $user, ?array $schema = null, int $maxTokens = 16000, string $effort = 'medium'): Completion;
}
