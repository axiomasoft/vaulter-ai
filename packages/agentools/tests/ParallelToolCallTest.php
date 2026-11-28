<?php

declare(strict_types=1);

use Vaulter\Ai\AgenTools\AgenToolsLlmPort;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Tests\Support\AgenToolsTestCase;

uses(AgenToolsTestCase::class);

test('a chat completion with two tool calls does not finish as the first call', function (): void {
    $port = $this->app->make(AgenToolsLlmPort::class);
    $method = new ReflectionMethod($port, 'handleChatCompletionsEvent');
    $state = ['pendingToolCalls' => [
        '0' => ['id' => 'call-a', 'name' => 'office_read', 'arguments' => '{"id":"a"}'],
        '1' => ['id' => 'call-b', 'name' => 'office_read', 'arguments' => '{"id":"b"}'],
    ]];
    $bytes = 0;
    $data = ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]];

    $tools = ['office_read' => []];
    expect(fn () => $method->invokeArgs($port, [$data, &$state, $tools, 1000, &$bytes, true]))
        ->toThrow(OfficeException::class);
});
