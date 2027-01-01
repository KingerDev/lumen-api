<?php

namespace Tests\Feature;

use App\Services\Ai\AnthropicLanguageModel;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use RuntimeException;
use Tests\TestCase;

/** Long replies arrive as a stream; the rest of the app must not notice. */
class AnthropicLanguageModelTest extends TestCase
{
    private array $sent = [];

    private function http(Response $response): Client
    {
        $stack = HandlerStack::create(new MockHandler([$response]));
        $stack->push(Middleware::history($this->sent));

        return new Client(['handler' => $stack]);
    }

    private function events(array $events): Response
    {
        $body = implode('', array_map(fn ($e) => "event: {$e['type']}\ndata: ".json_encode($e)."\n\n", $events));

        return new Response(200, ['Content-Type' => 'text/event-stream'], $body);
    }

    private function message(array $override = []): array
    {
        return [
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [], 'stop_reason' => null, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 70000, 'output_tokens' => 1],
            ...$override,
        ];
    }

    private function stream(string $stopReason): array
    {
        return [
            ['type' => 'message_start', 'message' => $this->message()],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '', 'signature' => '']],
            ['type' => 'ping'],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'signature_delta', 'signature' => 'sig']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => '{"title":"Rok, ']],
            ['type' => 'content_block_delta', 'index' => 1, 'delta' => ['type' => 'text_delta', 'text' => 'keď"}']],
            ['type' => 'content_block_stop', 'index' => 1],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null], 'usage' => ['output_tokens' => 9000]],
            ['type' => 'message_stop'],
        ];
    }

    public function test_a_long_reply_is_streamed_and_put_together(): void
    {
        $model = new AnthropicLanguageModel('k', 'claude-opus-5-5', streamingHttp: $this->http($this->events($this->stream('end_turn'))));

        $completion = $model->complete('systém', 'vstup', ['type' => 'object'], maxTokens: 48000, effort: 'high');

        $this->assertSame(['title' => 'Rok, keď'], $completion->json());
        $this->assertSame(70000, $completion->inputTokens);
        $this->assertSame(9000, $completion->outputTokens);

        $body = json_decode((string) $this->sent[0]['request']->getBody(), true);
        $this->assertTrue($body['stream']);
        $this->assertSame(48000, $body['max_tokens']);
        $this->assertSame('high', $body['output_config']['effort']);
        $this->assertSame(['type' => 'object'], $body['output_config']['format']['schema']);
    }

    public function test_a_stream_cut_short_or_out_of_tokens_is_an_error(): void
    {
        foreach ([$this->stream('max_tokens'), array_slice($this->stream('end_turn'), 0, 7)] as $events) {
            $model = new AnthropicLanguageModel('k', 'claude-opus-5-5', streamingHttp: $this->http($this->events($events)));

            try {
                $model->complete('s', 'u', maxTokens: 48000);
                $this->fail('Neúplná odpoveď prešla.');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('Odpoveď modelu', $e->getMessage());
            }
        }
    }

    public function test_a_short_reply_stays_a_plain_request(): void
    {
        $response = new Response(200, ['Content-Type' => 'application/json'], json_encode($this->message([
            'content' => [['type' => 'text', 'text' => 'ahoj']], 'stop_reason' => 'end_turn',
        ])));
        $model = new AnthropicLanguageModel('k', 'claude-opus-5-5', http: $this->http($response));

        $this->assertSame('ahoj', $model->complete('s', 'u')->text);
        $this->assertArrayNotHasKey('stream', json_decode((string) $this->sent[0]['request']->getBody(), true));
    }
}
