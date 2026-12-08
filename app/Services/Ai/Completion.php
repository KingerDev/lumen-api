<?php

namespace App\Services\Ai;

final readonly class Completion
{
    public function __construct(
        public string $text,
        public string $model,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
    ) {}

    /** @return array<string, mixed> */
    public function json(): array
    {
        return json_decode($this->text, true, flags: JSON_THROW_ON_ERROR);
    }
}
