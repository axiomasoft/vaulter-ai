<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Data\ResourceEntry;
use Vaulter\Ai\Core\Data\StoredProposal;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ResourceType;
use Vaulter\Ai\Core\Workspace\ProposalDiffBuilder;
use Vaulter\Ai\Documents\Commands\DeleteBlock;
use Vaulter\Ai\Documents\Commands\InsertBlock;
use Vaulter\Ai\Documents\Writing\TextProposalVisibility;
use Vaulter\Ai\Tests\Support\OfficeTestCase;

uses(OfficeTestCase::class);

function makeBlockProposal(string $command, array $preconditions, array $targets, string $summary, bool $hasPayload = true): StoredProposal
{
    $plan = new PreparedPlan(
        proposalId: '019a0000-0000-7000-8000-000000000001',
        command: $command,
        resourceId: 'res-doc-1',
        base: new Marker(generation: 1, position: 1),
        approval: ApprovalMode::Human,
        summary: $summary,
        targets: $targets,
        expiresAt: '2027-12-31T00:00:00Z',
        digest: str_repeat('a', 64),
        ownerKey: 'documents.single_text@1',
        preconditions: $preconditions,
    );

    return new StoredProposal(
        plan: $plan,
        decision: 'pending',
        policyRevision: '1',
        hasPayload: $hasPayload,
        createdAt: new DateTimeImmutable('2027-01-01T00:00:00Z'),
        effectiveSubject: 'user/1',
        tenantId: '1',
        projectScope: 'default',
    );
}

it('renders structured text_insert and text_delete diffs through ProposalDiffBuilder', function (): void {
    $builder = app(ProposalDiffBuilder::class);

    $insert = makeBlockProposal(
        InsertBlock::COMMAND,
        [
            'document_id' => '42',
            'anchor_block_id' => 'p42',
            'anchor_identity' => json_encode(['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Anchor text']]], JSON_THROW_ON_ERROR),
            'new_block_id' => 'p99',
            'position' => 'after',
            'block_type' => 'heading',
            'level' => 2,
            'text' => 'Inserted heading',
            'marks' => ['bold'],
        ],
        ['p42', 'p99'],
        'Insert heading after p42',
    );

    $insertDiff = $builder->build($insert);
    expect($insertDiff)->toMatchArray([
        'kind' => 'text_insert',
        'command' => InsertBlock::COMMAND,
        'anchor_block_id' => 'p42',
        'new_block_id' => 'p99',
        'position' => 'after',
        'block_type' => 'heading',
        'level' => 2,
        'text' => 'Inserted heading',
        'marks' => ['bold'],
        'anchor_excerpt' => 'Anchor text',
    ]);

    $delete = makeBlockProposal(
        DeleteBlock::COMMAND,
        [
            'document_id' => '42',
            'block_id' => 'p42',
            'section_path' => ['Section 1'],
            'block_identity' => json_encode([
                'type' => 'paragraph',
                'content' => [['type' => 'text', 'text' => 'Sensitive clause', 'marks' => [['type' => 'bold']]]],
            ], JSON_THROW_ON_ERROR),
        ],
        ['p42'],
        'Delete block p42',
    );

    $deleteDiff = $builder->build($delete);
    expect($deleteDiff)->toMatchArray([
        'kind' => 'text_delete',
        'command' => DeleteBlock::COMMAND,
        'block_id' => 'p42',
        'section_path' => ['Section 1'],
        'before_segments' => [['text' => 'Sensitive clause', 'marks' => [['type' => 'bold']]]],
    ]);
});

it('denies visibility for insert and delete proposals missing payload or block identifier', function (): void {
    $visibility = app(TextProposalVisibility::class);
    $viewer = new CallContext(
        tenantId: '1',
        projectScope: 'default',
        effectiveSubject: 'user/2',
    );
    $resource = new ResourceEntry(
        resourceId: 'res-doc-1',
        resourceType: ResourceType::Text,
        title: 'Contract',
    );

    $insertNoPayload = makeBlockProposal(InsertBlock::COMMAND, ['document_id' => '42', 'anchor_block_id' => 'p42'], ['p42', 'p99'], 'Insert', hasPayload: false);
    $deleteMissingId = makeBlockProposal(DeleteBlock::COMMAND, ['document_id' => '42'], ['p42'], 'Delete');

    expect($visibility->canView($viewer, $resource, $insertNoPayload))->toBeFalse()
        ->and($visibility->canView($viewer, $resource, $deleteMissingId))->toBeFalse();
});
