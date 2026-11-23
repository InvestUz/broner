<?php

namespace Tests\Feature;

use Anthropic\Client;
use App\Domain\Shared\DomainException;
use App\Domain\Telegram\AnalyticsAssistant;
use App\Domain\Telegram\ClaudeAnalyticsAssistant;
use App\Domain\Telegram\UnconfiguredAnalyticsAssistant;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/** Drives the real SDK against a canned HTTP transport, so no request leaves the machine. */
class ClaudeAnalyticsAssistantTest extends TestCase
{
    /** @var list<array{request: RequestInterface}> */
    private array $sent = [];

    public function test_it_sends_only_the_given_figures_and_returns_the_text_answer(): void
    {
        $assistant = $this->assistant(new Response(200, ['content-type' => 'application/json'], json_encode($this->message([
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'],
            ['type' => 'text', 'text' => 'Web brought in the most: 50 000 UZS.'],
        ]))));

        $answer = $assistant->answer('Which channel is best?', ['organization' => 'Alpha', 'channels' => ['web' => ['revenue_minor' => 5_000_000]]], 'ru');

        $this->assertSame('Web brought in the most: 50 000 UZS.', $answer);

        $request = $this->sent[0]['request'];
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('/v1/messages', $request->getUri()->getPath());
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $this->assertArrayNotHasKey('tools', $body); // the model is given no way to fetch anything itself
        $this->assertCount(1, $body['messages']);
        $this->assertStringContainsString('"organization":"Alpha"', $body['messages'][0]['content']);
        $this->assertStringContainsString('Reply in Russian.', $body['messages'][0]['content']);
        $this->assertStringContainsString('Question: Which channel is best?', $body['messages'][0]['content']);
    }

    public function test_a_refusal_or_provider_failure_becomes_a_plain_message_for_the_owner(): void
    {
        $refused = $this->assistant(new Response(200, ['content-type' => 'application/json'], json_encode($this->message([], 'refusal'))));
        try {
            $refused->answer('?', [], 'en');
            $this->fail('A refusal was returned as an answer.');
        } catch (DomainException $e) {
            $this->assertSame('analytics.declined', $e->errorCode);
        }

        $failing = $this->assistant(new Response(400, ['content-type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'bad']])));
        try {
            $failing->answer('?', [], 'en');
            $this->fail('A provider error was not surfaced.');
        } catch (DomainException $e) {
            $this->assertSame('analytics.unavailable', $e->errorCode);
        }
    }

    public function test_the_assistant_is_only_bound_when_a_key_is_configured(): void
    {
        config(['services.anthropic.key' => null]);
        $this->assertInstanceOf(UnconfiguredAnalyticsAssistant::class, app(AnalyticsAssistant::class));

        config(['services.anthropic.key' => 'sk-ant-test']);
        $this->assertInstanceOf(ClaudeAnalyticsAssistant::class, app(AnalyticsAssistant::class));
    }

    private function assistant(Response ...$responses): ClaudeAnalyticsAssistant
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->sent));
        $client = new Client(apiKey: 'sk-ant-test', requestOptions: ['transporter' => new Guzzle(['handler' => $stack]), 'maxRetries' => 0]);

        return new ClaudeAnalyticsAssistant($client, 'claude-opus-5-5');
    }

    /** @param list<array<string, mixed>> $content */
    private function message(array $content, string $stopReason = 'end_turn'): array
    {
        return [
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => $content, 'stop_reason' => $stopReason, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }
}
