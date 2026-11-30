<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Vaulter\Ai\Core\Contracts\RunDelegationStoreInterface;
use Vaulter\Ai\Core\Data\RunDelegation;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Tests\Support\LaravelAiTestCase;
use Vaulter\Ai\Tests\Support\TextCommandFixture;

uses(LaravelAiTestCase::class);

test('RunDelegationStoreInterface exposes #[Spi(Implement)] and v_ai_dispatches enforces tenant_id backfill, validation and immutability', function (): void {
    $attrs = (new ReflectionClass(RunDelegationStoreInterface::class))->getAttributes(Spi::class);
    expect($attrs)->toHaveCount(1)
        ->and($attrs[0]->newInstance()->kind)->toBe(SpiKind::Implement)
        ->and($attrs[0]->newInstance()->since)->toBe('1.0');

    $delegation = new RunDelegation(
        delegationId: 'del-1',
        tenantId: 't-alpha',
        runId: 'run-1',
        subject: 'user/1',
        issuedAt: '2026-11-30T00:00:00Z',
        expiresAt: '2026-11-30T00:15:00Z',
        activeRoleId: 'role-editor',
        claims: ['scope' => 'docs'],
    );
    expect($delegation->tenantId)->toBe('t-alpha')
        ->and($delegation->activeRoleId)->toBe('role-editor');

    $db = app(OfficeDatabase::class);
    $table = $db->table('ai_dispatches');
    expect(Schema::hasColumn($table, 'tenant_id'))->toBeTrue();

    $fixture = new TextCommandFixture($this->app, automatic: false);
    $proposalAlpha = $fixture->prepare('15', '30', 'p42');
    $proposalNull = $fixture->prepare('15', '35', 'p42');
    $proposalBad = $fixture->prepare('15', '40', 'p42');

    $routesTable = $db->table('ai_owner_routes');
    $proposalsTable = $db->table('ai_proposals');
    foreach ([$proposalAlpha->proposal_id, $proposalNull->proposal_id, $proposalBad->proposal_id] as $idx => $propId) {
        $propRow = $db->query('ai_proposals')->where('proposal_id', $propId)->first();
        expect($propRow)->not->toBeNull();
        $db->query('ai_owner_routes')->insertOrIgnore([
            'tenant_id' => $fixture->context->tenantId,
            'project_scope' => $fixture->context->projectScope,
            'effective_subject' => $fixture->context->effectiveSubject,
            'resource_id' => $fixture->node->id,
            'command_id' => 'cmd-trigger-'.$idx,
            'proposal_id' => $propId,
            'request_fingerprint' => $db->binaryLiteral(random_bytes(32)),
            'owner_key' => 'snapshot',
            'dedupe_until' => '2099-01-01 00:00:00',
        ]);
    }
    expect(Schema::hasTable($routesTable))->toBeTrue()
        ->and(Schema::hasTable($proposalsTable))->toBeTrue();

    $migration = require __DIR__.'/../database/migrations/0001_01_01_000707_add_tenant_to_ai_dispatches.php';
    $migration->down();
    expect(Schema::hasColumn($table, 'tenant_id'))->toBeFalse();

    $legacyEvent = $db->newUuid();
    $db->query('ai_dispatches')->insert([
        'event_id' => $legacyEvent,
        'proposal_id' => $proposalNull->proposal_id,
    ]);
    $migration->up();
    expect($db->query('ai_dispatches')->where('event_id', $legacyEvent)->value('tenant_id'))
        ->toBe($fixture->context->tenantId);
    $db->query('ai_dispatches')->where('event_id', $legacyEvent)->delete();

    // 1. Backfills tenant_id from v_ai_owner_routes when omitted.
    $eventBackfill = $db->newUuid();
    $db->query('ai_dispatches')->insert([
        'event_id' => $eventBackfill,
        'proposal_id' => $proposalNull->proposal_id,
    ]);
    expect($db->query('ai_dispatches')->where('event_id', $eventBackfill)->value('tenant_id'))
        ->toBe($fixture->context->tenantId);

    // 2. Accepts explicit matching tenant_id and rejects updates trying cross-tenant mutation.
    $eventExplicit = $db->newUuid();
    $db->query('ai_dispatches')->insert([
        'event_id' => $eventExplicit,
        'tenant_id' => $fixture->context->tenantId,
        'proposal_id' => $proposalAlpha->proposal_id,
    ]);
    expect(static fn () => $db->query('ai_dispatches')->where('event_id', $eventExplicit)->update([
        'tenant_id' => '999',
    ]))->toThrow(QueryException::class);

    // 3. Rejects mismatched tenant_id against owner route.
    expect(static fn () => $db->query('ai_dispatches')->insert([
        'event_id' => $db->newUuid(),
        'tenant_id' => '999',
        'proposal_id' => $proposalBad->proposal_id,
    ]))->toThrow(QueryException::class);

    // 4. Fails closed when proposal has no owner route.
    expect(static fn () => $db->query('ai_dispatches')->insert([
        'event_id' => $db->newUuid(),
        'tenant_id' => $fixture->context->tenantId,
        'proposal_id' => $db->newUuid(),
    ]))->toThrow(QueryException::class);
});
