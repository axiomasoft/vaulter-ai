<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Contracts\Office;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\ContentProtectionPolicy;
use Vaulter\Ai\Core\Data\OfficeRequest;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TestActor;
use Vaulter\Ai\Tests\Support\TestOwner;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;
use Vaulter\Drive\Facades\Vaulter;

uses(OfficeTestCase::class);

test('a protected outline page does not skip visible blocks or claim the outline is complete', function (): void {
    Config::set('vaulter-ai-documents.default_tenant_id', '701');

    $actor = TestActor::query()->create(['name' => 'Writer', 'email' => 'outline-writer@example.test']);
    $owner = TestOwner::query()->create(['name' => 'Org 701']);
    $drive = Vaulter::drive($owner)->asSystem('seed');
    $drive->access()->grant($drive->root()->id, new GrantInput(Subject::ofModel($actor), RoleRegistry::WRITER));
    $acting = $drive->actingAs($actor);

    $node = Documents::in($acting)->create('Paged outline', 'vaulter/rich-text', [
        'type' => 'doc',
        'content' => [
            [
                'type' => 'heading',
                'attrs' => ['blockId' => 'hidden', 'level' => 6],
                'content' => [['type' => 'text', 'text' => 'Secret']],
            ],
            [
                'type' => 'paragraph',
                'attrs' => ['blockId' => 'a'],
                'content' => [['type' => 'text', 'text' => 'Alpha']],
            ],
            [
                'type' => 'paragraph',
                'attrs' => ['blockId' => 'b'],
                'content' => [['type' => 'text', 'text' => 'Beta']],
            ],
            [
                'type' => 'paragraph',
                'attrs' => ['blockId' => 'c'],
                'content' => [['type' => 'text', 'text' => 'Gamma']],
            ],
        ],
    ]);

    $policy = ContentProtectionPolicy::fromArray([
        'rules' => [
            ['mode' => 'hidden', 'attribute' => 'level', 'value' => 6],
        ],
    ]);
    $context = new CallContext(
        tenantId: '701',
        projectScope: 'default',
        effectiveSubject: 'user/'.$actor->getKey(),
        profile: 'documents',
        policyRevision: '1',
        driveId: (string) $drive->snapshot()->id,
        actor: $actor,
        attributes: ['content_protection' => $policy],
    );
    $office = $this->app->make(Office::class);
    $read = static fn (?string $cursor) => $office->handle($context, new OfficeRequest(1, OfficeOperation::Read, (object) [
        'resource_id' => (string) $node->id,
        'selector' => (object) ['kind' => 'text_outline'],
        'limit' => 2,
        ...($cursor !== null ? ['cursor' => $cursor] : []),
    ]));

    $first = $read(null);
    expect($first->ok)->toBeTrue();
    $firstIds = array_map(static fn (object $block): string => (string) $block->block_id, $first->result->data->blocks);
    expect($firstIds)->toBe(['a', 'b'])
        ->and($first->result->truncated)->toBeTrue();

    $second = $read((string) $first->result->next_cursor);
    expect($second->ok)->toBeTrue();
    $secondIds = array_map(static fn (object $block): string => (string) $block->block_id, $second->result->data->blocks);
    expect($secondIds)->toBe(['c'])
        ->and($second->result->truncated)->toBeFalse();
});
