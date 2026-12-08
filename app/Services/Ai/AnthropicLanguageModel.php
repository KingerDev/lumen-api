<?php

namespace App\Services\Ai;

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;
use RuntimeException;

class AnthropicLanguageModel implements LanguageModel
{
    private Client $client;

    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        private string $model,
    ) {
        $this->client = new Client(apiKey: $apiKey, requestOptions: [
            // The SDK does not enforce a timeout itself; the HTTP client does.
            // A weekly profile rewrite reads months of notes — give it room.
            'transporter' => new GuzzleClient(['timeout' => 300.0]),
            'maxRetries' => 2,
        ]);
    }

    public function complete(string $system, string $user, ?array $schema = null, int $maxTokens = 16000): Completion
    {
        $message = $this->client->messages->create(
            model: $this->model,
            maxTokens: $maxTokens,
            // Thinking is always on for this model; effort is the dial. A
            // journal read is judgement work, not a lookup — medium is enough.
            outputConfig: array_filter([
                'effort' => 'medium',
                'format' => $schema ? ['type' => 'json_schema', 'schema' => $schema] : null,
            ]),
            system: $system,
            messages: [['role' => 'user', 'content' => $user]],
        );

        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('Model odmietol požiadavku: '.($message->stopDetails?->category ?? 'bez kategórie'));
        }

        if ($message->stopReason === 'max_tokens') {
            throw new RuntimeException('Odpoveď modelu bola odrezaná (max_tokens).');
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        return new Completion(
            text: trim($text),
            model: $message->model,
            inputTokens: $message->usage->inputTokens,
            outputTokens: $message->usage->outputTokens,
        );
    }
}
