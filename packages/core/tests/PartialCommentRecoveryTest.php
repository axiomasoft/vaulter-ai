<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Operations\StepCommitCoordinator;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Core\Persistence\Runs;
use Vaulter\Ai\Documents\Commands\AddComment;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TextCommandFixture;
use Vaulter\Documents\Facades\Documents;
use Vaulter\Drive\Access\Roles\RoleRegistry;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Data\Access\GrantInput;

uses(OfficeTestCase::class);

test('a lost comment result reconciles twice and a changed workbook blocks the remaining intent', function (): void {
    $text = new TextCommandFixture($this->app);
    $sheet = new SheetCommandFixture($this->app);
    Config::set('vaulter-ai.profiles.documents.commands', [AddComment::COMMAND]);
    $sheet->drive->access()->grant($sheet->drive->root()->id, new GrantInput(Subject::ofModel($text->actor), RoleRegistry::READER));
    $context = new CallContext('61', 'default', $text->context->effectiveSubject, actor: $text->actor);
    $runs = app(Runs::class);
    $run = $runs->createOrFind($context, 'office', 'two-comments', '1', []);
    $coordinator = app(StepCommitCoordinator::class);
    $steps = [];
    foreach (['p42', 'p71'] as $block) {
        $read = $text->call(OfficeOperation::Read, ['selector' => (object) ['kind' => 'text_block', 'block_id' => $block]], $context);
        $prepared = $text->call(OfficeOperation::Prepare, [
            'command' => AddComment::COMMAND, 'read_token' => $read->result->read_token,
            'arguments' => (object) [
                'block_id' => $block, 'body' => "Check line {$block}",
                'citation' => (object) [
                    'kind' => 'sheet_ref', 'resource_id' => $sheet->node->id, 'sheet_id' => 'expenses',
                    'table_id' => 'costs', 'row_id' => 'r-telecom', 'column_id' => 'actual',
                    'revision_marker' => (object) [
                        'generation' => $sheet->catalog()['marker']->generation,
                        'position' => $sheet->catalog()['marker']->position,
                    ],
                ],
            ],
        ], $context);
        $plan = $prepared->result;
        $stored = app(Proposals::class)->find($context, $text->node->id, $plan->proposal_id);
        $steps[$block] = $runs->beginCommitStep(
            $context, $run->runId, $text->node->id, $plan->proposal_id, $plan->digest, 'intent-'.$block, $stored->plan->ownerKey,
        );
        expect($steps[$block]->resumeInput['expected_base'])->toBe($stored->plan->base->toArray());
        if ($block === 'p42') {
            $first = $text->call(OfficeOperation::Commit, $text->commitInput($plan, 'intent-p42'), $context);
            $receipt = $first->result->receipt_id;
        }
    }

    // The owner accepted p42. No worker has persisted the response in the step ledger.
    expect($runs->findStep($context, $run->runId, $steps['p42']->stepId)->receiptId)->toBeNull();
    $sheet->humanInsertRowBefore('expenses', 'costs', 'r-telecom', ['plan' => 100, 'actual' => 90]);
    foreach ([1, 2] as $attempt) {
        $resumed = $coordinator->resumeStep($context, $run->runId, $steps['p42']->stepId);
        expect($resumed['step']->receiptId)->toBe($receipt)
            ->and($resumed['step']->state)->toBe('finished');
    }
    $late = $runs->updateStep($context, $run->runId, $steps['p42']->stepId, 'waiting', safeError: 'temporarily_unavailable');
    expect($late->state)->toBe('finished');
    foreach (['at_commit' => 'passed', 'current' => 'failed'] as $mode => $expected) {
        $verification = $text->call(OfficeOperation::Verify, ['receipt_id' => $receipt, 'mode' => $mode], $context);
        expect($verification->result->outcome)->toBe($expected);
    }
    $remaining = $coordinator->resumeStep($context, $run->runId, $steps['p71']->stepId);
    expect($remaining['response']->errorCode)->toBe(ErrorCode::ScopeChanged)
        ->and($remaining['step']->safeError)->toBe('scope_changed')
        ->and(Documents::comments($text->drive->actingAs($text->actor))->list($text->node->id)->items)->toHaveCount(1);
});
