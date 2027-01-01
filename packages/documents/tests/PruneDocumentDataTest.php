<?php

declare(strict_types=1);

use Vaulter\Ai\Core\Enums\OfficeOperation;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Ai\Tests\Support\TextCommandFixture;

uses(OfficeTestCase::class);

test('dry run counts the checkpoint orphaned by the last expired proposal', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $fixture->prepare();
    $db = app(OfficeDatabase::class);
    $db->query('ai_review_backfills')->insert(['tenant_id' => $fixture->context->tenantId]);
    $db->query('ai_read_tokens')->delete();
    $db->query('ai_proposal_payloads')->delete();
    $this->fixedClock->advanceSeconds(8 * 86400);
    $this->artisan('office:prune-data --dry-run')->expectsOutput('Dry run: would prune 2 expired records.')->assertSuccessful();
    expect($db->query('ai_review_backfills')->count())->toBe(1);
    $this->artisan('office:prune-data')->expectsOutput('Pruned 2 expired records.')->assertSuccessful();
    expect($db->query('ai_review_backfills')->count())->toBe(0);
});

test('document pruning limits orphaned checkpoints and retains tenants with live proposals', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $fixture->prepare();
    $db = app(OfficeDatabase::class);
    $db->query('ai_review_backfills')->insert([
        ['tenant_id' => $fixture->context->tenantId],
        ['tenant_id' => 'orphan-b'],
        ['tenant_id' => 'orphan-a'],
    ]);

    $this->artisan('office:prune-data --limit=1 --dry-run')->expectsOutput('Dry run: would prune 1 expired records.')->assertSuccessful();
    expect($db->query('ai_review_backfills')->count())->toBe(3);
    $this->artisan('office:prune-data --limit=1')->expectsOutput('Pruned 1 expired records.')->assertSuccessful();
    expect($db->query('ai_review_backfills')->orderBy('tenant_id')->pluck('tenant_id')->all())
        ->toBe([$fixture->context->tenantId, 'orphan-b']);
});

test('document pruning previews and removes expired evidence while retaining command identity', function (): void {
    $fixture = new TextCommandFixture($this->app);
    $commit = $fixture->call(OfficeOperation::Commit, $fixture->commitInput($fixture->prepare()));
    $receipt = $commit->result->receipt_id;
    $db = app(OfficeDatabase::class);
    $evidence = $db->query('ai_text_command_evidence')->where('receipt_id', $receipt);
    $evidence->update(['expires_at' => $db->utcTimestamp($this->fixedClock->now())]);

    $this->artisan('office:prune-data --dry-run')->expectsOutput('Dry run: would prune 1 expired records.')->assertSuccessful();
    expect($evidence->exists())->toBeTrue();
    $this->artisan('office:prune-data')->expectsOutput('Pruned 1 expired records.')->assertSuccessful();
    expect($evidence->exists())->toBeFalse()
        ->and($db->query('ai_text_commands')->where('receipt_id', $receipt)->exists())->toBeTrue();
});
