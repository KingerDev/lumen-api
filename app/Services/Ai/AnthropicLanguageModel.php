<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Lib\Streaming\MessageAccumulator;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;
use RuntimeException;

class AnthropicLanguageModel implements LanguageModel
{
    /** Longer replies are streamed: one silent request would hit the HTTP timeout. */
    private const STREAM_ABOVE = 16000;

    private Client $client;

    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        private string $model,
        ?ClientInterface $http = null,
        ?ClientInterface $streamingHttp = null,
    ) {
        $this->client = new Client(apiKey: $apiKey, requestOptions: [
            // The SDK does not enforce a timeout itself; the HTTP client does.
            // A weekly profile rewrite reads months of notes — give it room.
            'transporter' => $http ?? new GuzzleClient(['timeout' => 300.0]),
            // No overall limit here, only on silence: the API sends pings
            // while the model thinks, so a quiet minute means a dead stream.
            'streamingTransporter' => $streamingHttp
                ?? new GuzzleClient(['stream' => true, 'connect_timeout' => 15.0, 'read_timeout' => 120.0]),
            'maxRetries' => 2,
        ]);
    }

    public function complete(string $system, string $user, ?array $schema = null, int $maxTokens = 16000, string $effort = 'medium'): Completion
    {
        $request = [
            'model' => $this->model,
            'maxTokens' => $maxTokens,
            // Thinking is always on for this model; effort is the dial. A
            // journal read is judgement work, not a lookup — medium is enough
            // for a day, a whole year asks for more.
            'outputConfig' => array_filter([
                'effort' => $effort,
                'format' => $schema ? ['type' => 'json_schema', 'schema' => $schema] : null,
            ]),
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ];

        $message = $maxTokens > self::STREAM_ABOVE
            ? $this->stream($request)
            : $this->client->messages->create(...$request);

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

    /** @param  array<string, mixed>  $request */
    private function stream(array $request): mixed
    {
        $accumulator = MessageAccumulator::forMessages();

        foreach ($this->client->messages->createStream(...$request) as $event) {
            $accumulator->accumulate($event);
        }

        if (! $accumulator->isComplete()) {
            throw new RuntimeException('Odpoveď modelu sa prerušila v polovici.');
        }

        return $accumulator->message();
    }
}
