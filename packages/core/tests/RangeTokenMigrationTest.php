<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Orchestra\Testbench\TestCase;
use PgSql\Connection;
use PgSql\Result;
use Vaulter\Ai\Core\Contracts\Clock;
use Vaulter\Ai\Core\Contracts\TransactionRunner;
use Vaulter\Ai\Core\Data\CallContext;
use Vaulter\Ai\Core\Data\Marker;
use Vaulter\Ai\Core\Data\ReadPage;
use Vaulter\Ai\Core\Exceptions\OfficeException;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Persistence\PayloadCipher;
use Vaulter\Ai\Core\Persistence\ReadTokens;
use Vaulter\Ai\Core\Schema\OfficeCoreSchema;
use Vaulter\Ai\Documents\Persistence\VaulterTransactionRunner;
use Vaulter\Ai\Tests\Support\FixedClock;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Configuration\TenancyOptions;
use Vaulter\Contracts\Tenancy\TenantResolver;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Testing\Support\SuiteDatabaseConnection;
use Vaulter\Testing\Tenancy\MutableTenantResolver;

uses(TestCase::class);

beforeEach(function (): void {
    SuiteDatabaseConnection::skipOnForeignEngine($this);
    $this->app['config']->set('database.connections.range_tokens', [
        ...SuiteDatabaseConnection::resolve(),
        'prefix' => 'fixture_',
    ]);
    $this->app['config']->set('vaulter-ai.database.connection', 'range_tokens');
    $this->app['config']->set('vaulter-ai.database.table_prefix', 'range_'.bin2hex(random_bytes(4)).'_');
});

function rangeTokenMigration(): Migration
{
    return require __DIR__.'/../database/migrations/0001_01_01_000707_allow_sheet_range_read_tokens.php';
}

function rangeTokenTable(OfficeDatabase $db): string
{
    return $db->connection()->getQueryGrammar()->wrapTable($db->table('ai_read_tokens'));
}

function createLegacyReadTokenTable(OfficeDatabase $db): void
{
    $ddl = file_get_contents(__DIR__.'/fixtures/read-tokens-v1.sql');
    $commands = preg_split('/^-- (?:pgsql|sqlite)\R/m', $ddl);
    $sql = $commands[$db->driver() === 'pgsql' ? 1 : 2];

    $table = rangeTokenTable($db);
    $conn = $db->connection();
    $conn->unprepared(strtr($sql, [
        '{{table}}' => $table,
        '{{expiry_index}}' => $conn->getQueryGrammar()->wrap($db->table('ai_read_tokens_expiry')),
    ]));
    $extra = $conn->getQueryGrammar()->wrap($db->table('ai_read_tokens_resource'));
    $conn->statement("CREATE INDEX {$extra} ON {$table} (resource_id, expires_at) WHERE complete_scope");
}

/** @return array<string, mixed> */
function storedLegacyToken(OfficeDatabase $db, string $token): array
{
    $row = (array) $db->query('ai_read_tokens')->where('token_hash', $db->binaryLiteral(hash('sha256', $token, true)))->first();
    foreach (['token_hash', 'encrypted_selector_dependencies'] as $column) {
        $row[$column] = $db->decodeBinary($row[$column]);
    }

    return $row;
}

function migrationReadPage(string $kind): ReadPage
{
    return new ReadPage(new Marker(7, 42), (object) [], false, null, $kind, '2', true, ['block_id' => 'p42']);
}

/** Write the original 14 fields as the P3 binary does on the four- and five-kind schemas. */
function issueLegacyRangeToken(OfficeDatabase $db, CallContext $context, string $kind, int $ttl): string
{
    $token = 'rt-'.bin2hex(random_bytes(24));
    $hash = hash('sha256', $token, true);
    $page = migrationReadPage($kind);
    $now = app(Clock::class)->now();
    $encrypted = app(PayloadCipher::class)->encrypt(
        ['selector_kind' => $kind, 'dependencies' => $page->selectorDependencies],
        [$db->table('ai_read_tokens'), $context->tenantId, $context->projectScope, $context->effectiveSubject, 'book-17', bin2hex($hash)],
    );
    $db->query('ai_read_tokens')->insert([
        'token_hash' => $db->binaryLiteral($hash),
        'tenant_id' => $context->tenantId,
        'project_scope' => $context->projectScope,
        'effective_subject' => $context->effectiveSubject,
        'resource_id' => 'book-17',
        'selector_kind' => $kind,
        'source_generation' => $page->marker->generation,
        'source_position' => $page->marker->position,
        'schema_revision' => $page->schemaRevision,
        'complete_scope' => $page->completeScope,
        'issued_at' => $db->utcTimestamp($now),
        'expires_at' => $db->utcTimestamp($now->modify('+'.$ttl.' seconds')),
        'key_id' => $encrypted['key_id'],
        'encrypted_selector_dependencies' => $db->binaryLiteral($encrypted['ciphertext']),
    ]);

    return $token;
}

function assertSelectorKindCheckViolation(QueryException $exception): void
{
    expect($exception->getMessage())->toMatch('/^SQLSTATE\[23514\]|\bCHECK constraint failed\b/i');
}

test('upgrades the four-kind store in place, preserves legacy tokens and indexes, and supports a guarded downgrade', function (): void {
    $db = $this->app->make(OfficeDatabase::class);
    $conn = $db->connection();
    $clock = new FixedClock;
    $this->app->instance(Clock::class, $clock);
    $tokens = $this->app->make(ReadTokens::class);
    $context = new CallContext('tenant-a', 'budget', 'user/1');
    $migration = rangeTokenMigration();

    expect($migration->getConnection())->toBe('range_tokens');

    try {
        createLegacyReadTokenTable($db);
        $legacy = issueLegacyRangeToken($db, $context, 'text_block', 600);
        $original = storedLegacyToken($db, $legacy);
        $legacyRecord = $tokens->verify($context, $legacy, 'book-17');
        $indexes = $conn->getSchemaBuilder()->getIndexes($db->table('ai_read_tokens'));
        $issueRange = fn () => issueLegacyRangeToken($db, $context, 'sheet_range', 30);

        expect(array_keys($original))->toBe([
            'token_hash', 'tenant_id', 'project_scope', 'effective_subject', 'resource_id', 'selector_kind',
            'source_generation', 'source_position', 'schema_revision', 'complete_scope', 'issued_at',
            'expires_at', 'key_id', 'encrypted_selector_dependencies',
        ])
            ->and($original['token_hash'])->toBe(hash('sha256', $legacy, true))
            ->and($legacyRecord->dependencies)->toBe(['block_id' => 'p42'])
            ->and($legacyRecord->expiresAt)->toEqual($clock->now()->modify('+600 seconds'))
            ->and($indexes)->toHaveCount(3)
            ->and($issueRange)->toThrow(assertSelectorKindCheckViolation(...));

        $conn->enableQueryLog();
        $migration->up();
        if ($db->driver() === 'pgsql') {
            expect($conn->getQueryLog()[0]['query'])->toBe('LOCK TABLE '.rangeTokenTable($db).' IN ACCESS EXCLUSIVE MODE');
        }
        expect(storedLegacyToken($db, $legacy))->toBe($original)
            ->and($tokens->verify($context, $legacy, 'book-17'))->toEqual($legacyRecord)
            ->and($conn->getSchemaBuilder()->getIndexes($db->table('ai_read_tokens')))->toBe($indexes)
            ->and(fn () => $tokens->verify(new CallContext('tenant-a', 'budget', 'user/2'), $legacy, 'book-17'))
            ->toThrow(OfficeException::class, 'Resource is unavailable.');

        foreach (['text_outline', 'text_block', 'sheet_catalog', 'sheet_table'] as $kind) {
            $token = issueLegacyRangeToken($db, $context, $kind, 600);
            expect($tokens->verify($context, $token, 'book-17')->selectorKind)->toBe($kind);
        }
        $range = $issueRange();
        expect($tokens->verify($context, $range, 'book-17')->selectorKind)->toBe('sheet_range')
            ->and(fn () => issueLegacyRangeToken($db, $context, 'unknown', 600))
            ->toThrow(assertSelectorKindCheckViolation(...));

        $conn->flushQueryLog();
        $migration->up();
        expect(implode("\n", array_column($conn->getQueryLog(), 'query')))->not->toMatch('/\b(?:CREATE|DROP|ALTER)\b/i')
            ->and($db->query('ai_read_tokens')->count())->toBe(6)
            ->and(storedLegacyToken($db, $legacy))->toBe($original);

        $conn->flushQueryLog();
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'while sheet_range tokens exist');
        if ($db->driver() === 'pgsql') {
            expect($conn->getQueryLog()[0]['query'])->toBe('LOCK TABLE '.rangeTokenTable($db).' IN ACCESS EXCLUSIVE MODE');
        }
        expect(implode("\n", array_column($conn->getQueryLog(), 'query')))->not->toMatch('/\b(?:CREATE|DROP|ALTER)\b/i')
            ->and($tokens->verify($context, $range, 'book-17')->selectorKind)->toBe('sheet_range')
            ->and($db->query('ai_read_tokens')->count())->toBe(6);

        $clock->advanceSeconds(31);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'while sheet_range tokens exist');
        expect($db->query('ai_read_tokens')->where('expires_at', '<=', $db->utcTimestamp($clock->now()))->delete())->toBe(1);
        $migration->down();
        $conn->flushQueryLog();
        $migration->down();
        expect(implode("\n", array_column($conn->getQueryLog(), 'query')))->not->toMatch('/\b(?:CREATE|DROP|ALTER)\b/i')
            ->and($issueRange)->toThrow(assertSelectorKindCheckViolation(...))
            ->and($db->query('ai_read_tokens')->count())->toBe(5)
            ->and(storedLegacyToken($db, $legacy))->toBe($original)
            ->and($tokens->verify($context, $legacy, 'book-17'))->toEqual($legacyRecord)
            ->and($conn->getSchemaBuilder()->getIndexes($db->table('ai_read_tokens')))->toBe($indexes);
    } finally {
        $conn->statement('DROP TABLE IF EXISTS '.rangeTokenTable($db));
    }
});

test('clean install already accepts all five selector kinds and rejects other kinds', function (): void {
    $db = $this->app->make(OfficeDatabase::class);
    $schema = $this->app->make(OfficeCoreSchema::class);
    $this->app->instance(Clock::class, new FixedClock);
    $tokens = $this->app->make(ReadTokens::class);
    $context = new CallContext('tenant-a', 'budget', 'user/1');
    $migration = rangeTokenMigration();

    try {
        $schema->createAll();
        foreach (['text_outline', 'text_block', 'sheet_catalog', 'sheet_table', 'sheet_range'] as $kind) {
            $token = issueLegacyRangeToken($db, $context, $kind, 600);
            expect($tokens->verify($context, $token, 'book-17')->selectorKind)->toBe($kind);
        }

        expect(fn () => issueLegacyRangeToken($db, $context, 'unknown', 600))
            ->toThrow(assertSelectorKindCheckViolation(...))
            ->and($db->query('ai_read_tokens')->count())->toBe(5);

        $conn = $db->connection();
        $conn->enableQueryLog();
        $migration->up();
        expect(implode("\n", array_column($conn->getQueryLog(), 'query')))->not->toMatch('/\b(?:CREATE|DROP|ALTER)\b/i')
            ->and($db->query('ai_read_tokens')->count())->toBe(5);
    } finally {
        $schema->dropAll();
    }
});

test('SQLite restores the original table, ciphertext and indexes when failure follows the copy', function (): void {
    $db = $this->app->make(OfficeDatabase::class);
    if ($db->driver() !== 'sqlite') {
        $this->markTestSkipped('This scenario injects a failure into the SQLite table rebuild.');
    }

    $conn = $db->connection();
    createLegacyReadTokenTable($db);
    $this->app->instance(Clock::class, new FixedClock);
    $tokens = $this->app->make(ReadTokens::class);
    $context = new CallContext('tenant-a', 'budget', 'user/1');
    $legacy = issueLegacyRangeToken($db, $context, 'text_block', 600);
    $original = storedLegacyToken($db, $legacy);
    $before = $conn->select('SELECT type, name, sql FROM sqlite_master ORDER BY type, name');
    $fail = true;
    $conn->beforeExecuting(static function (string $sql) use (&$fail): void {
        if ($fail && str_starts_with($sql, 'ALTER TABLE ')) {
            $fail = false;
            throw new RuntimeException('Injected failure after row copy and before rename.');
        }
    });

    $migration = rangeTokenMigration();
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Injected failure')
        ->and($conn->select('SELECT type, name, sql FROM sqlite_master ORDER BY type, name'))->toEqual($before)
        ->and(storedLegacyToken($db, $legacy))->toBe($original)
        ->and(fn () => issueLegacyRangeToken($db, $context, 'sheet_range', 600))
        ->toThrow(assertSelectorKindCheckViolation(...));

    $migration->up();
    expect($tokens->verify($context, $legacy, 'book-17')->dependencies)->toBe(['block_id' => 'p42'])
        ->and($db->query('ai_read_tokens')->count())->toBe(1)
        ->and(storedLegacyToken($db, $legacy))->toBe($original)
        ->and($conn->select("SELECT type, name, sql FROM sqlite_master WHERE type = 'index' ORDER BY name"))
        ->toEqual(array_values(array_filter($before, static fn (object $entry): bool => $entry->type === 'index')));
})->group('p32:sqlite');

test('PostgreSQL locks the read-token table first in both migration directions on the shared RLS connection', function (): void {
    $config = $this->app['config'];
    $config->set('vaulter.database.connection', 'range_tokens');
    $config->set('vaulter.tenancy.rls', true);
    $this->app->instance(DatabaseOptions::class, DatabaseOptions::fromArray($config->get('vaulter.database')));
    $this->app->instance(TenancyOptions::class, TenancyOptions::fromArray($config->get('vaulter.tenancy')));
    $this->app->instance(TenantResolver::class, new MutableTenantResolver);
    $this->app->scoped(TransactionRunner::class, VaulterTransactionRunner::class);

    $db = $this->app->make(OfficeDatabase::class);
    $conn = $db->connection();
    $table = rangeTokenTable($db);
    $migration = rangeTokenMigration();

    expect($conn)->toBe($this->app->make(VaulterDatabase::class)->connection());

    try {
        createLegacyReadTokenTable($db);
        $conn->enableQueryLog();
        $db->transaction(static fn () => null);
        expect($conn->getQueryLog()[0]['query'] ?? null)->toStartWith("SELECT set_config('vaulter.tenant_id', ?, true)");

        $firstQueries = [];
        foreach (['up', 'down'] as $direction) {
            $conn->flushQueryLog();
            $migration->{$direction}();
            $firstQueries[$direction] = $conn->getQueryLog()[0]['query'] ?? null;
        }

        $lock = "LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE";
        expect($firstQueries)->toBe(['up' => $lock, 'down' => $lock]);
    } finally {
        $conn->statement("DROP TABLE IF EXISTS {$table}");
    }
})->group('engine:pgsql');

test('PostgreSQL serializes a concurrent range insert with downgrade in both orders', function (): void {
    $db = $this->app->make(OfficeDatabase::class);
    $conn = $db->connection();
    $this->app->instance(Clock::class, new FixedClock);
    $tokens = $this->app->make(ReadTokens::class);
    $context = new CallContext('tenant-a', 'budget', 'user/1');
    $table = rangeTokenTable($db);
    $migration = rangeTokenMigration();
    $settings = $conn->getConfig();
    $dsn = [];
    foreach (['host' => 'host', 'port' => 'port', 'database' => 'dbname', 'username' => 'user', 'password' => 'password'] as $setting => $parameter) {
        $value = str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $settings[$setting]);
        $dsn[] = "{$parameter}='{$value}'";
    }
    $writer = pg_connect(implode(' ', $dsn).' connect_timeout=5', PGSQL_CONNECT_FORCE_NEW);
    expect($writer)->toBeInstanceOf(Connection::class);
    pg_query($writer, "SET statement_timeout = '10s'");

    try {
        createLegacyReadTokenTable($db);
        $legacy = issueLegacyRangeToken($db, $context, 'text_block', 600);
        $migration->up();
        $insert = <<<SQL
            INSERT INTO {$table}
            SELECT decode($1, 'hex'), tenant_id, project_scope, effective_subject, resource_id, 'sheet_range',
                source_generation, source_position, schema_revision, complete_scope, issued_at, expires_at,
                key_id, encrypted_selector_dependencies
            FROM {$table} WHERE selector_kind = 'text_block'
            SQL;
        $writerPid = pg_get_pid($writer);
        $locker = $conn->scalar('SELECT pg_backend_pid()');
        $sent = false;

        $conn->beforeExecuting(static function (string $sql) use ($conn, $writer, $writerPid, $locker, $insert, &$sent): void {
            if ($sent || ! str_starts_with($sql, 'select exists') || ! str_contains($sql, 'selector_kind')) {
                return;
            }

            $sent = true;
            expect(pg_send_query_params($writer, $insert, [hash('sha256', 'blocked-writer')]))->toBeTrue();
            $deadline = microtime(true) + 5;
            do {
                if ($conn->scalar('SELECT ? = ANY(pg_blocking_pids(?))', [$locker, $writerPid]) === true) {
                    return;
                }
                usleep(10_000);
            } while (microtime(true) < $deadline);

            throw new RuntimeException('Range writer did not wait for the downgrade table lock.');
        });

        $migration->down();
        expect($sent)->toBeTrue();
        $result = pg_get_result($writer);
        expect($result)->toBeInstanceOf(Result::class)
            ->and(pg_result_error_field($result, PGSQL_DIAG_SQLSTATE))->toBe('23514')
            ->and(pg_get_result($writer))->toBeFalse()
            ->and($db->query('ai_read_tokens')->count())->toBe(1);

        $migration->up();
        expect(pg_query_params($writer, $insert, [hash('sha256', 'first-writer')]))->toBeInstanceOf(Result::class)
            ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'while sheet_range tokens exist')
            ->and($db->query('ai_read_tokens')->where('selector_kind', 'sheet_range')->count())->toBe(1)
            ->and($tokens->verify($context, $legacy, 'book-17')->selectorKind)->toBe('text_block');
    } finally {
        pg_close($writer);
        $conn->statement("DROP TABLE IF EXISTS {$table}");
    }
})->group('engine:pgsql');

test('000712 expands selector_kind and resource_type constraints in place and guards downgrade on SQLite and PostgreSQL', function (): void {
    $db = $this->app->make(OfficeDatabase::class);
    $schema = $this->app->make(OfficeCoreSchema::class);
    $clock = new FixedClock;
    $this->app->instance(Clock::class, $clock);
    $tokens = $this->app->make(ReadTokens::class);
    $context = new CallContext('tenant-a', 'budget', 'user/1');
    /** @var Migration $migration */
    $migration = require __DIR__.'/../database/migrations/0001_01_01_000712_expand_office_resource_types_and_selectors.php';

    try {
        $schema->createAll();
        $migration->up();

        $slidesToken = issueLegacyRangeToken($db, $context, 'slides_outline', 600);
        expect($tokens->verify($context, $slidesToken, 'book-17')->selectorKind)->toBe('slides_outline');

        $now = $db->utcTimestamp($clock->now());
        $expires = $db->utcTimestamp($clock->now()->modify('+600 seconds'));
        $db->query('ai_search_pages')->insert([
            'snapshot_id' => '019a0000-0000-7000-8000-000000000001',
            'tenant_id' => 'tenant-a',
            'project_scope' => 'budget',
            'effective_subject' => 'user/1',
            'query_hash' => $db->binaryLiteral(hash('sha256', 'q', true)),
            'sort_version' => 1,
            'issued_at' => $now,
            'expires_at' => $expires,
        ]);
        $db->query('ai_search_items')->insert([
            'snapshot_id' => '019a0000-0000-7000-8000-000000000001',
            'ordinal' => 0,
            'resource_id' => 'deck-1',
            'resource_type' => 'slides',
        ]);

        // Guarded downgrade fails while extended tokens or search items exist.
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'extended read tokens exist');
        $db->query('ai_read_tokens')->where('selector_kind', 'slides_outline')->delete();

        expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'extended search items exist');
        $db->query('ai_search_items')->where('resource_type', 'slides')->delete();

        // Once extended rows are cleared, downgrade succeeds and re-enforces legacy constraints.
        $migration->down();
        expect(fn () => issueLegacyRangeToken($db, $context, 'slides_outline', 600))
            ->toThrow(assertSelectorKindCheckViolation(...));
    } finally {
        $schema->dropAll();
    }
});
