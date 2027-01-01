<?php

declare(strict_types=1);

namespace Vaulter\Ai\Mcp\Tests;

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Vaulter\Ai\Mcp\Tests\Support\McpTestFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

const NOTIFICATION = '{"jsonrpc":"2.0","method":"notifications/initialized","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28"}}}';

test('all MCP routes share the IP limit even with rotating bearer tokens', function (): void {
    new McpTestFixture(app(Application::class));
    Config::set('vaulter-ai-mcp.throttle.max_attempts', 2);

    mcpPost($this, '{}', token: 'random-one')->assertUnauthorized();
    mcpPost($this, '{}', token: 'random-two')->assertUnauthorized();
    mcpPost($this, '{}', token: 'random-three')->assertTooManyRequests();
    $this->get('/mcp/office')->assertTooManyRequests();
    $this->get('/.well-known/oauth-protected-resource/mcp/office')->assertTooManyRequests();
    Http::assertSentCount(2);
});

test('the bearer limit also applies across IP addresses', function (): void {
    new McpTestFixture(app(Application::class));
    Config::set('vaulter-ai-mcp.throttle.max_attempts', 1);

    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
    mcpPost($this, NOTIFICATION)->assertAccepted();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2']);
    mcpPost($this, NOTIFICATION)->assertTooManyRequests();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.3']);
    mcpPost($this, NOTIFICATION, token: 'tok-c')->assertAccepted();
});

test('invalid transport is rejected before introspection', function (): void {
    new McpTestFixture(app(Application::class));
    Config::set('vaulter-ai-mcp.max_body_bytes', 8);

    mcpPost($this, '{}', ['Content-Type' => 'text/plain'])->assertStatus(415);
    mcpPost($this, '{}', ['Accept' => 'application/json'])->assertStatus(406);
    mcpPost($this, str_repeat('x', 9))->assertStatus(413);
    Http::assertNothingSent();
});

test('cached claims respect expiry and not-before on the office clock', function (int $offset): void {
    $fixture = new McpTestFixture(app(Application::class));
    $fixture->tokens['tok-a']['exp'] = $this->fixedClock->now()->getTimestamp() + 10;
    Event::fake([KeyWritten::class]);

    mcpPost($this, NOTIFICATION)->assertAccepted();
    mcpPost($this, NOTIFICATION)->assertAccepted();
    Event::assertDispatched(KeyWritten::class, static fn (KeyWritten $event): bool => $event->seconds === 10
        && preg_match('/^vaulter-ai-mcp:introspection:[a-f0-9]{64}:'.hash('sha256', 'tok-a').'$/', $event->key) === 1);
    $this->fixedClock->advanceSeconds($offset);
    mcpPost($this, NOTIFICATION)->assertUnauthorized();
    Http::assertSentCount(1);
})->with([10, -61]);

test('inactive tokens are cached only for the configured introspection context', function (): void {
    new McpTestFixture(app(Application::class));

    mcpPost($this, '{}', token: 'unknown')->assertUnauthorized();
    mcpPost($this, '{}', token: 'unknown')->assertUnauthorized();
    Http::assertSentCount(1);
    Config::set('vaulter-ai-mcp.issuer', 'https://other.example.test');
    mcpPost($this, '{}', token: 'unknown')->assertUnauthorized();
    Http::assertSentCount(2);
});

test('authorization server outages are retried on the next request', function (bool $disconnect): void {
    new McpTestFixture(app(Application::class));
    $endpoint = 'https://id.example.test/outage';
    Config::set('vaulter-ai-mcp.introspection_endpoint', $endpoint);
    $attempts = 0;
    Http::fake([$endpoint => static function () use (&$attempts, $disconnect) {
        $attempts++;
        if ($disconnect) {
            throw new ConnectionException;
        }

        return Http::response([], 503);
    }]);

    mcpPost($this, '{}')->assertStatus(503);
    mcpPost($this, '{}')->assertStatus(503);
    expect($attempts)->toBe(2);
})->with([true, false]);

test('positive and negative results expire independently without extending on hits', function (): void {
    new McpTestFixture(app(Application::class));
    Config::set('vaulter-ai-mcp.introspection_cache_seconds', 10);
    Config::set('vaulter-ai-mcp.introspection_negative_cache_seconds', 20);

    foreach ([0, 6, 12, 21] as $elapsed) {
        $this->travel($elapsed)->seconds(function (): void {
            mcpPost($this, NOTIFICATION)->assertAccepted();
            mcpPost($this, NOTIFICATION, token: 'inactive')->assertUnauthorized();
        });
        Http::assertSentCount(match ($elapsed) {
            0, 6 => 2,
            12 => 3,
            21 => 4,
        });
    }
});

test('transient 429 and not-yet-valid responses are not negatively cached and client id isolates cache entries', function (): void {
    $fixture = new McpTestFixture(app(Application::class));
    $endpoint = 'https://id.example.test/edge';
    Config::set('vaulter-ai-mcp.introspection_endpoint', $endpoint);
    Config::set('vaulter-ai-mcp.introspection_client_id', 'client-a');
    $base = [
        ...$fixture->tokens['tok-a'],
        'exp' => now()->addMinutes(5)->getTimestamp(),
    ];
    Http::fakeSequence($endpoint)
        ->push([], 429)
        ->push([...$base, 'nbf' => now()->addSeconds(5)->getTimestamp()], 200)
        ->push($base, 200)
        ->push(['active' => false], 200);

    mcpPost($this, NOTIFICATION)->assertUnauthorized();
    mcpPost($this, NOTIFICATION)->assertUnauthorized();
    $this->travel(6)->seconds(function (): void {
        mcpPost($this, NOTIFICATION)->assertAccepted();
        Config::set('vaulter-ai-mcp.introspection_client_id', 'client-b');
        mcpPost($this, NOTIFICATION)->assertUnauthorized();
    });
    Http::assertSentCount(4);
    expect($fixture->tokens)->toHaveKey('tok-a');
});
