<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Read\HostSearchCitations;

test('host citations skip empty searches and isolate source failures to one authorized resource', function (): void {
    $context = new CallContext('tenant', 'project', 'editor');
    $entries = [
        new ResourceEntry('other', ResourceType::Cloud, 'Other type'),
        new ResourceEntry('unavailable', ResourceType::Board, 'Unavailable'),
        new ResourceEntry('empty', ResourceType::Board, 'No matches'),
        new ResourceEntry('board', ResourceType::Board, 'Board'),
    ];
    $calls = [];
    $search = static function (CallContext $caller, ResourceEntry $entry, string $query) use (&$calls): array {
        $calls[] = [$caller, $entry, $query];

        return match ($entry->resourceId) {
            'unavailable' => throw new RuntimeException('Source unavailable'),
            'empty' => [],
            default => [['node_id' => 'node', 'frame_id' => 'frame', 'snippet' => 'match']],
        };
    };
    $provider = new HostSearchCitations($search, ResourceType::Board, 'board_node', 'node_id', 'frame_id');
    $disabled = new HostSearchCitations(null, ResourceType::Board, 'board_node', 'node_id', 'frame_id');
    expect($disabled->citationsFor($context, 'match', $entries))->toBe([]);
    expect($provider->citationsFor($context, null, $entries))->toBe([]);
    expect($provider->citationsFor($context, '   ', $entries))->toBe([]);
    expect($provider->citationsFor($context, 'match', []))->toBe([]);
    expect($provider->citationsFor($context, ' match ', $entries))->toBe([
        'board' => [['kind' => 'board_node', 'node_id' => 'node', 'snippet' => 'match', 'frame_id' => 'frame']],
    ]);
    expect($calls)->toBe([
        [$context, $entries[1], 'match'],
        [$context, $entries[2], 'match'],
        [$context, $entries[3], 'match'],
    ]);
});

test('host citations whitelist configured fields and count only valid matches toward each resource limit', function (): void {
    $context = new CallContext('tenant', 'project', 'editor');
    $snippet = str_repeat('界', 1024);
    $search = static fn (): array => [
        false,
        ['snippet' => 'missing id'],
        ['message_id' => '', 'snippet' => 'empty id'],
        ['message_id' => 1, 'snippet' => 'wrong type'],
        ['message_id' => 'msg', 'snippet' => null],
        ['message_id' => 'one', 'thread_id' => 'thread', 'snippet' => $snippet.'!', 'kind' => 'wrong', 'extra' => 'ignore'],
        ['message_id' => 'two', 'thread_id' => '', 'snippet' => ''],
        ...array_fill(0, 10, ['message_id' => 'three', 'thread_id' => 2, 'snippet' => 'text']),
    ];
    $provider = new HostSearchCitations($search, ResourceType::Mail, 'mail_message', 'message_id', 'thread_id');
    $expected = [
        ['kind' => 'mail_message', 'message_id' => 'one', 'snippet' => $snippet, 'thread_id' => 'thread'],
        ['kind' => 'mail_message', 'message_id' => 'two', 'snippet' => ''],
        ...array_fill(0, 8, ['kind' => 'mail_message', 'message_id' => 'three', 'snippet' => 'text']),
    ];
    expect($provider->citationsFor($context, 'text', [
        new ResourceEntry('a', ResourceType::Mail, 'A'),
        new ResourceEntry('b', ResourceType::Mail, 'B'),
    ]))->toBe(['a' => $expected, 'b' => $expected]);
});

test('an optional path limit truncates multibyte text independently of the snippet and id', function (): void {
    $provider = new HostSearchCitations(
        static fn (): array => [['node_id' => 'node', 'snippet' => 'result', 'path' => '/資料/file']],
        ResourceType::Cloud, 'cloud_node', 'node_id', 'path', optionalFieldLimit: 3,
    );

    expect($provider->citationsFor(new CallContext('tenant', 'project', 'editor'), 'file', [
        new ResourceEntry('drive', ResourceType::Cloud, 'Drive'),
    ]))->toBe(['drive' => [['kind' => 'cloud_node', 'node_id' => 'node', 'snippet' => 'result', 'path' => '/資料']]]);
});
