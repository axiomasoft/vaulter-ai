<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\ConditionalGuardedCommandOwner;
use Vaulter\Ai\Core\Data\CommandScope;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\PreparedPlan;
use Vaulter\Ai\Core\Enums\ApprovalMode;
use Vaulter\Ai\Core\Enums\ErrorCode;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\OwnerRoutes;
use Vaulter\Ai\Core\Persistence\Proposals;
use Vaulter\Ai\Sheets\Commands\FillFormula;
use Vaulter\Ai\Sheets\Host\DriveWorkbookOperations;
use Vaulter\Ai\Sheets\Host\SheetDocumentAccess;
use Vaulter\Ai\Sheets\Host\WorkbookProblemMapper;
use Vaulter\Ai\Sheets\Tests\Support\SheetCommandFixture;
use Vaulter\Ai\Sheets\Writing\SheetCommandOwner;
use Vaulter\Ai\Tests\Support\OfficeTestCase;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Contracts\GuardedWorkbookOperations;
use Vaulter\Sheets\Contracts\WorkbookOperations;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Data\WorkbookMarker;
use Vaulter\Sheets\Data\WorkbookProblem;

uses(OfficeTestCase::class);

it('maps the extended guarded workbook problem codes to expected Office ErrorCodes', function (string $problem, ErrorCode $expected): void {
    expect(WorkbookProblemMapper::mapErrorCode($problem))->toBe($expected);
})->with([
    'guard_rejected' => ['guard_rejected', ErrorCode::PreconditionFailed],
    'permission_denied' => ['permission_denied', ErrorCode::ResourceUnavailable],
    'name_conflict' => ['name_conflict', ErrorCode::PreconditionFailed],
    'reconciliation_blocked' => ['reconciliation_blocked', ErrorCode::TemporarilyUnavailable],
    'contention' => ['contention', ErrorCode::TemporarilyUnavailable],
    'lease_lost' => ['lease_lost', ErrorCode::TemporarilyUnavailable],
]);

it('executes SheetCommandOwner guarded commits with exact connection, true guard return, and untouched OfficeException propagation', function (): void {
    $fixture = new SheetCommandFixture($this->app);
    $db = app(OfficeDatabase::class);
    $seenConnection = null;
    $seenFingerprint = null;
    $guardResult = null;

    $port = new class($seenConnection, $seenFingerprint, $guardResult) implements GuardedWorkbookOperations, WorkbookOperations
    {
        public function __construct(
            public ?Connection &$seenConnection,
            public ?string &$seenFingerprint,
            public ?bool &$guardResult,
        ) {}

        public function catalog(DriveContext $context, string $node): array
        {
            return ['marker' => ['generation' => 1, 'position' => 2], 'commands' => ['fill_formula']];
        }

        public function readTable(DriveContext $context, string $node, string $table, ?array $columns = null, ?array $rowIds = null): array
        {
            return [];
        }

        public function prepareFormula(DriveContext $context, string $node, string $table, string $destination, string $left, string $right, string $scope): array
        {
            return [];
        }

        public function commit(DriveContext $context, string $node, WorkbookCommand $command): array
        {
            throw new LogicException('Must use commitGuarded.');
        }

        public function status(DriveContext $context, string $node, string $command): array
        {
            throw new LogicException('Must use guardedStatus.');
        }

        public function verify(DriveContext $context, string $node, string $command): array
        {
            return [];
        }

        public function commitGuarded(DriveContext $context, string $node, WorkbookCommand $command, Connection $connection, Closure $guard): array
        {
            $this->seenConnection = $connection;
            $this->seenFingerprint = $command->fingerprint();
            $this->guardResult = $guard($connection, new WorkbookMarker(1, 2, str_repeat('a', 64)));

            return ['state' => 'committed', 'command_id' => $command->id, 'receipt_id' => 'rcpt-1', 'marker' => ['generation' => 1, 'position' => 3]];
        }

        public function guardedStatus(DriveContext $context, string $node, string $command, ?string $fingerprint = null): array
        {
            $this->seenFingerprint = $fingerprint;
            throw new WorkbookProblem('resource_unavailable', 404);
        }
    };

    $this->app->instance(WorkbookOperations::class, $port);
    $this->app->forgetInstance(DriveWorkbookOperations::class);

    $owner = app(SheetCommandOwner::class);
    expect($owner)->toBeInstanceOf(ConditionalGuardedCommandOwner::class)
        ->and($owner->supportsGuardedCommit())->toBeTrue();

    $scope = new CommandScope($fixture->context, $fixture->node->id, 'cmd-guarded-1');
    $plan = new PreparedPlan(
        proposalId: 'prop-1',
        command: FillFormula::COMMAND,
        resourceId: $fixture->node->id,
        base: new Marker(1, 2),
        approval: ApprovalMode::Human,
        summary: 'Subtract B from C',
        targets: ['r1'],
        expiresAt: '2030-01-01T00:00:00Z',
        digest: str_repeat('a', 64),
        ownerKey: SheetCommandOwner::KEY,
        preconditions: [
            'schema' => (int) $fixture->snapshot()->schemaVersion,
            'write_mode' => 'snapshot',
            'op' => 'subtract',
            'sheet_id' => 's1',
            'table_id' => 't1',
            'scope' => 'fixed_members',
            'destination_column_id' => 'd',
            'left_column_id' => 'l',
            'right_column_id' => 'r',
            'row_ids' => ['r1'],
            'expected_destination' => [['number' => 1]],
            'expected_inputs' => ['r1' => ['left' => ['number' => 3], 'right' => ['number' => 2]]],
        ],
    );

    $outcome = $owner->commitGuarded($scope, $plan, static function (): void {});
    expect($outcome->state)->toBe('committed')
        ->and($outcome->receiptId)->toBe('rcpt-1')
        ->and($seenConnection)->toBe($db->connection())
        ->and($guardResult)->toBeTrue()
        ->and($seenFingerprint)->not->toBeNull();

    expect(fn () => $owner->commitGuarded($scope, $plan, static function (): never {
        throw OfficeException::temporarilyUnavailable('lease expired');
    }))->toThrow(OfficeException::class, 'lease expired');
});

it('recovers ordinary commands without an Office database even when the port supports guards', function (): void {
    $fixture = new SheetCommandFixture($this->app);
    $port = Mockery::mock(WorkbookOperations::class, GuardedWorkbookOperations::class);
    $port->shouldNotReceive('guardedStatus');
    $port->shouldReceive('status')->once()->andReturn([
        'state' => 'committed',
        'command_id' => 'cmd-ordinary',
        'receipt_id' => 'rcpt-ordinary',
        'marker' => ['generation' => 1, 'position' => 3],
    ]);
    $this->app->instance(WorkbookOperations::class, $port);
    $this->app->forgetInstance(DriveWorkbookOperations::class);
    $owner = new SheetCommandOwner(app(SheetDocumentAccess::class), app(OwnerRoutes::class), app(Proposals::class), app(Clock::class));
    $scope = new CommandScope($fixture->context, $fixture->node->id, 'cmd-ordinary');

    expect($owner->supportsGuardedCommit())->toBeFalse()
        ->and($owner->status($scope)->receiptId)->toBe('rcpt-ordinary');
});
