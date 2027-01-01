<?php

declare(strict_types=1);

namespace Vaulter\Ai\Core\Schema;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use RuntimeException;
use Throwable;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;

/**
 * Physical schema builder for the 10 AI Core tables defined in docs/database/sql/ai-core.sql.
 * Supports PostgreSQL 18+ (native uuidv7(), COLLATE "C", bytea, CHECKs, partial indexes) and SQLite for unit tests.
 */
final readonly class OfficeCoreSchema
{
    private const array DROP_ORDER = [
        'ai_run_steps',
        'ai_run_inputs',
        'ai_runs',
        'ai_dispatches',
        'ai_owner_routes',
        'ai_proposal_payloads',
        'ai_proposals',
        'ai_search_items',
        'ai_search_pages',
        'ai_read_tokens',
    ];

    private const string READ_TOKENS = 'ai_read_tokens';

    private const string LEGACY_TOKEN_KINDS = "'text_outline','text_block','sheet_catalog','sheet_table'";

    private const string RANGE_TOKEN_KINDS = self::LEGACY_TOKEN_KINDS.",'sheet_range'";

    private const string LEGACY_RESOURCE_TYPES = "'text','sheet'";

    private const string EXPANDED_RESOURCE_TYPES = "'text','sheet','pdf','html','slides','board','mail','cloud'";

    public function __construct(
        private OfficeDatabase $db,
    ) {}

    public function createAll(): void
    {
        $conn = $this->db->connection();
        $statements = $conn->getDriverName() === 'pgsql' ? $this->pgsqlStatements() : $this->sqliteStatements();
        foreach ($statements as $statement) {
            $conn->statement($statement);
        }

        $this->addDispatchTenant();
        $this->addRunControls();
        $this->addGenerationAttempts();
    }

    public function updateDispatchRecovery(bool $enabled): void
    {
        $connection = $this->db->connection();
        $schema = $connection->getSchemaBuilder();
        $dispatches = $this->db->table('ai_dispatches');
        $runs = $this->db->table('ai_runs');
        if (! $schema->hasTable($dispatches) || ! $schema->hasTable($runs)) {
            return;
        }
        if ($schema->hasColumn($dispatches, 'last_error') !== $enabled) {
            $schema->table($dispatches, static function (Blueprint $table) use ($enabled): void {
                if ($enabled) {
                    $table->string('last_error', 64)->nullable();
                } else {
                    $table->dropColumn('last_error');
                }
            });
        }
        if ($schema->hasColumn($runs, 'worker_managed') !== $enabled) {
            $schema->table($runs, static function (Blueprint $table) use ($enabled): void {
                if ($enabled) {
                    $table->boolean('worker_managed')->default(false);
                } else {
                    $table->dropColumn('worker_managed');
                }
            });
            if ($enabled) {
                // Custom executor channels can also contain caller-managed drafts.
                $this->db->query('ai_runs')->where('channel', 'chat')->update(['worker_managed' => true]);
            }
        }
        $extra = $enabled ? ",'reconcile'" : '';
        $connection->statement("DROP INDEX IF EXISTS {$this->idx('ai_runs_ready')}");
        $connection->statement("CREATE INDEX {$this->idx('ai_runs_ready')} ON {$this->q('ai_runs')} (next_attempt_at, run_id) WHERE state IN ('queued','running','partially_applied'{$extra})");
    }

    public function addGenerationAttempts(): void
    {
        $schema = $this->db->connection()->getSchemaBuilder();
        $runs = $this->db->table('ai_runs');
        if (! $schema->hasColumn($runs, 'generation_attempts')) {
            $schema->table($runs, static function (Blueprint $table): void {
                $table->integer('generation_attempts')->default(0);
            });
        }
    }

    public function dropGenerationAttempts(): void
    {
        $schema = $this->db->connection()->getSchemaBuilder();
        $runs = $this->db->table('ai_runs');
        if ($schema->hasColumn($runs, 'generation_attempts')) {
            $schema->table($runs, static function (Blueprint $table): void {
                $table->dropColumn('generation_attempts');
            });
        }
    }

    public function addRunControls(): void
    {
        $db = $this->db;
        $schema = $db->connection()->getSchemaBuilder();
        $runs = $db->table('ai_runs');
        $steps = $db->table('ai_run_steps');
        if (! $schema->hasColumn($steps, 'verified_at_commit')) {
            $schema->table($steps, static function (Blueprint $table): void {
                $table->boolean('verified_at_commit')->nullable();
            });
        }
        if ($schema->hasColumn($runs, 'run_controls')) {
            return;
        }
        $schema->table($runs, static function (Blueprint $table): void {
            $table->text('run_controls')->nullable();
            $table->timestampTz('context_until', 6)->nullable();
            $table->timestampTz('context_pruned_at', 6)->nullable();
            $table->index(['context_pruned_at', 'context_until'], $table->getTable().'_context_expiry');
        });
    }

    public function dropRunControls(): void
    {
        $db = $this->db;
        $schema = $db->connection()->getSchemaBuilder();
        $runs = $db->table('ai_runs');
        // A rolling rollback must retain existing counters, audit and retention deadlines.
        if (! $schema->hasColumn($runs, 'run_controls') || $db->query('ai_runs')->whereNotNull('run_controls')->exists()) {
            return;
        }
        $steps = $db->table('ai_run_steps');
        if ($schema->hasColumn($steps, 'verified_at_commit') && ! $db->query('ai_run_steps')->whereNotNull('verified_at_commit')->exists()) {
            $schema->table($steps, static function (Blueprint $table): void {
                $table->dropColumn('verified_at_commit');
            });
        }
        $schema->table($runs, static function (Blueprint $table): void {
            $table->dropIndex($table->getTable().'_context_expiry');
            $table->dropColumn(['run_controls', 'context_until', 'context_pruned_at']);
        });
    }

    public function dropAll(): void
    {
        $conn = $this->db->connection();
        $grammar = $conn->getQueryGrammar();
        foreach (self::DROP_ORDER as $entity) {
            $table = $grammar->wrapTable($this->db->table($entity));
            $conn->statement("DROP TABLE IF EXISTS {$table}");
        }
        if ($conn->getDriverName() === 'pgsql') {
            $conn->statement("DROP FUNCTION IF EXISTS {$this->idx('ai_dispatches_tenant_guard_fn')}()");
        }
    }

    public function addDispatchTenant(): void
    {
        $this->db->transaction(function (): void {
            $connection = $this->db->connection();
            if ($connection->getSchemaBuilder()->hasColumn($this->db->table('ai_dispatches'), 'tenant_id')) {
                return;
            }

            $dispatches = $this->q('ai_dispatches');
            $ownerRoutes = $this->q('ai_owner_routes');
            $pgsql = $connection->getDriverName() === 'pgsql';

            if ($pgsql) {
                $connection->statement(<<<SQL
                    ALTER TABLE {$dispatches} ADD COLUMN tenant_id varchar(255) COLLATE "C"
                    CHECK (octet_length(tenant_id) BETWEEN 1 AND 255)
                    SQL);
                $this->createPostgresDispatchTenantGuard($dispatches, $ownerRoutes);
            } else {
                $connection->statement(<<<SQL
                    ALTER TABLE {$dispatches} ADD COLUMN tenant_id text
                    CHECK (length(CAST(tenant_id AS BLOB)) BETWEEN 1 AND 255)
                    SQL);
                $this->createSqliteDispatchTenantGuards($dispatches, $ownerRoutes);
            }

            $connection->statement(<<<SQL
                UPDATE {$dispatches} AS dispatch
                SET tenant_id = (SELECT r.tenant_id FROM {$ownerRoutes} r WHERE r.proposal_id = dispatch.proposal_id)
                WHERE tenant_id IS NULL
                SQL);
            if ($pgsql) {
                $connection->statement("ALTER TABLE {$dispatches} ALTER COLUMN tenant_id SET NOT NULL");
            }
            $connection->statement("CREATE INDEX {$this->idx('ai_dispatches_tenant_ready')} ON {$dispatches} (tenant_id, available_at, event_id) WHERE state = 'ready'");
        });
    }

    public function dropDispatchTenant(): void
    {
        $this->db->transaction(function (): void {
            $connection = $this->db->connection();
            if (! $connection->getSchemaBuilder()->hasColumn($this->db->table('ai_dispatches'), 'tenant_id')) {
                return;
            }

            $dispatches = $this->q('ai_dispatches');
            if ($connection->getDriverName() === 'pgsql') {
                $connection->statement("DROP TRIGGER {$this->idx('ai_dispatches_tenant_guard_trg')} ON {$dispatches}");
                $connection->statement("DROP FUNCTION {$this->idx('ai_dispatches_tenant_guard_fn')}()");
            } else {
                $connection->statement("DROP TRIGGER {$this->idx('ai_dispatches_tenant_insert_guard')}");
                $connection->statement("DROP TRIGGER {$this->idx('ai_dispatches_tenant_backfill')}");
                $connection->statement("DROP TRIGGER {$this->idx('ai_dispatches_tenant_update_guard')}");
            }

            $connection->statement("DROP INDEX {$this->idx('ai_dispatches_tenant_ready')}");
            $connection->statement("ALTER TABLE {$dispatches} DROP COLUMN tenant_id");
        });
    }

    private function createPostgresDispatchTenantGuard(string $dispatches, string $ownerRoutes): void
    {
        $connection = $this->db->connection();
        $connection->statement(strtr(
            <<<'SQL'
            CREATE OR REPLACE FUNCTION __GUARD_FN__() RETURNS trigger AS $vaulter_dispatch_guard$
            DECLARE
                route_tenant varchar(255);
            BEGIN
                SELECT r.tenant_id INTO route_tenant
                FROM __OWNER_ROUTES__ r
                WHERE r.proposal_id = NEW.proposal_id;

                IF route_tenant IS NULL OR octet_length(route_tenant) = 0 THEN
                    RAISE EXCEPTION 'Missing owner route tenant for proposal %', NEW.proposal_id
                        USING ERRCODE = '23514';
                END IF;

                IF NEW.tenant_id IS NULL OR octet_length(NEW.tenant_id) = 0 THEN
                    NEW.tenant_id := route_tenant;
                ELSIF NEW.tenant_id <> route_tenant THEN
                    RAISE EXCEPTION 'Dispatch tenant_id % does not match owner route tenant %', NEW.tenant_id, route_tenant
                        USING ERRCODE = '23514';
                END IF;

                IF TG_OP = 'UPDATE' AND OLD.tenant_id IS NOT NULL AND OLD.tenant_id IS DISTINCT FROM NEW.tenant_id THEN
                    RAISE EXCEPTION 'Dispatch tenant_id is immutable'
                        USING ERRCODE = '23514';
                END IF;

                RETURN NEW;
            END;
            $vaulter_dispatch_guard$ LANGUAGE plpgsql
            SQL,
            [
                '__GUARD_FN__' => $this->idx('ai_dispatches_tenant_guard_fn'),
                '__OWNER_ROUTES__' => $ownerRoutes,
            ],
        ));
        $connection->statement("CREATE TRIGGER {$this->idx('ai_dispatches_tenant_guard_trg')} BEFORE INSERT OR UPDATE OF tenant_id, proposal_id ON {$dispatches} FOR EACH ROW EXECUTE FUNCTION {$this->idx('ai_dispatches_tenant_guard_fn')}()");
    }

    private function createSqliteDispatchTenantGuards(string $dispatches, string $ownerRoutes): void
    {
        $connection = $this->db->connection();
        $connection->statement(<<<SQL
        CREATE TRIGGER {$this->idx('ai_dispatches_tenant_insert_guard')}
        BEFORE INSERT ON {$dispatches}
        FOR EACH ROW
        BEGIN
            SELECT CASE
                WHEN NOT EXISTS (
                    SELECT 1 FROM {$ownerRoutes} r
                    WHERE r.proposal_id = NEW.proposal_id AND length(CAST(r.tenant_id AS BLOB)) > 0
                ) THEN RAISE(ABORT, 'Missing owner route tenant for dispatch')
                WHEN NEW.tenant_id IS NOT NULL AND length(CAST(NEW.tenant_id AS BLOB)) > 0 AND NEW.tenant_id <> (
                    SELECT r.tenant_id FROM {$ownerRoutes} r WHERE r.proposal_id = NEW.proposal_id
                ) THEN RAISE(ABORT, 'Dispatch tenant_id does not match owner route')
            END;
        END
        SQL);
        $connection->statement(<<<SQL
        CREATE TRIGGER {$this->idx('ai_dispatches_tenant_backfill')}
        AFTER INSERT ON {$dispatches}
        FOR EACH ROW
        WHEN NEW.tenant_id IS NULL OR length(CAST(NEW.tenant_id AS BLOB)) = 0
        BEGIN
            UPDATE {$dispatches}
            SET tenant_id = (
                SELECT r.tenant_id FROM {$ownerRoutes} r WHERE r.proposal_id = NEW.proposal_id
            )
            WHERE event_id = NEW.event_id;
        END
        SQL);
        $connection->statement(<<<SQL
        CREATE TRIGGER {$this->idx('ai_dispatches_tenant_update_guard')}
        BEFORE UPDATE OF tenant_id, proposal_id ON {$dispatches}
        FOR EACH ROW
        BEGIN
            SELECT CASE
                WHEN NEW.tenant_id IS NULL OR length(CAST(NEW.tenant_id AS BLOB)) = 0
                    THEN RAISE(ABORT, 'Dispatch tenant_id must not be null')
                WHEN OLD.tenant_id IS NOT NULL AND length(CAST(OLD.tenant_id AS BLOB)) > 0 AND NEW.tenant_id <> OLD.tenant_id
                    THEN RAISE(ABORT, 'Dispatch tenant_id is immutable')
                WHEN NEW.tenant_id <> COALESCE((
                    SELECT r.tenant_id FROM {$ownerRoutes} r WHERE r.proposal_id = NEW.proposal_id
                ), '') THEN RAISE(ABORT, 'Dispatch tenant_id does not match owner route')
            END;
        END
        SQL);
    }

    public function createChatTables(): void
    {
        $this->db->transaction(function (): void {
            $connection = $this->db->connection();
            $pgsql = $this->db->driver() === 'pgsql';
            if ($pgsql) {
                $connection->statement("SET LOCAL lock_timeout = '2s'");
                $connection->statement("SET LOCAL statement_timeout = '15s'");
            }

            $sessions = $this->q('ai_chat_sessions');
            $messages = $this->q('ai_chat_messages');
            $events = $this->q('ai_chat_events');
            $calls = $this->q('ai_tool_calls');
            $runs = $this->q('ai_runs');
            $steps = $this->q('ai_run_steps');
            $proposals = $this->q('ai_proposals');
            $uuid = $pgsql ? 'uuid' : 'text';
            $uuidDefault = $pgsql ? ' DEFAULT uuidv7()' : '';
            $stamp = $pgsql ? 'timestamptz' : 'text';
            $binary = $pgsql ? 'bytea' : 'blob';
            $opaque = $pgsql ? 'varchar(255) COLLATE "C"' : 'text COLLATE BINARY';
            $bytes = $pgsql ? 'octet_length' : 'length';
            $scope = $pgsql
                ? "jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(resource_scope_json) = 'array')"
                : "text NOT NULL DEFAULT '[]' CHECK (json_valid(resource_scope_json) AND json_type(resource_scope_json) = 'array')";
            $opaqueLength = static fn (string $column): string => $pgsql
                ? "octet_length({$column}) BETWEEN 1 AND 255"
                : "length(CAST({$column} AS blob)) BETWEEN 1 AND 255";

            $connection->statement(<<<SQL
                CREATE TABLE {$sessions} (
                    session_id {$uuid} PRIMARY KEY NOT NULL{$uuidDefault},
                    tenant_id {$opaque} NOT NULL CHECK ({$opaqueLength('tenant_id')}),
                    project_scope {$opaque} NOT NULL CHECK ({$opaqueLength('project_scope')}),
                    owner_subject {$opaque} NOT NULL CHECK ({$opaqueLength('owner_subject')}),
                    profile_revision varchar(128) NOT NULL CHECK (length(profile_revision) BETWEEN 1 AND 128),
                    state varchar(16) NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'archived', 'deleted')),
                    last_seq bigint NOT NULL DEFAULT 0 CHECK (last_seq >= 0),
                    retention_until {$stamp} NOT NULL,
                    created_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    CHECK (retention_until > created_at)
                )
                SQL);
            $connection->statement("CREATE INDEX {$this->idx('ai_chat_sessions_scope')} ON {$sessions} (tenant_id, project_scope, owner_subject, updated_at DESC, session_id)");
            $connection->statement("CREATE INDEX {$this->idx('ai_chat_sessions_retention')} ON {$sessions} (retention_until)");

            $connection->statement(<<<SQL
                CREATE TABLE {$messages} (
                    session_id {$uuid} NOT NULL REFERENCES {$sessions}(session_id) ON DELETE CASCADE,
                    message_id {$opaque} NOT NULL CHECK ({$opaqueLength('message_id')}),
                    role varchar(16) NOT NULL CHECK (role IN ('user', 'assistant', 'system')),
                    author_subject {$opaque} CHECK ({$opaqueLength('author_subject')}),
                    content_digest {$binary} NOT NULL CHECK ({$bytes}(content_digest) = 32),
                    run_id {$uuid} REFERENCES {$runs}(run_id) ON DELETE RESTRICT,
                    resource_scope_json {$scope},
                    key_id varchar(128) NOT NULL CHECK (length(key_id) BETWEEN 1 AND 128),
                    encrypted_body {$binary} NOT NULL CHECK ({$bytes}(encrypted_body) > 0),
                    created_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (session_id, message_id)
                )
                SQL);
            $connection->statement("CREATE UNIQUE INDEX {$this->idx('ai_chat_messages_run')} ON {$messages} (run_id) WHERE role = 'user' AND run_id IS NOT NULL");
            $connection->statement("CREATE INDEX {$this->idx('ai_chat_messages_run_fk_idx')} ON {$messages} (run_id)");

            $connection->statement(<<<SQL
                CREATE TABLE {$events} (
                    session_id {$uuid} NOT NULL REFERENCES {$sessions}(session_id) ON DELETE CASCADE,
                    seq bigint NOT NULL CHECK (seq > 0),
                    event_id {$uuid} NOT NULL UNIQUE{$uuidDefault},
                    run_id {$uuid} REFERENCES {$runs}(run_id) ON DELETE SET NULL,
                    event_type varchar(32) NOT NULL CHECK (event_type IN (
                        'assistant.delta', 'assistant.interrupted', 'tool.requested',
                        'approval.required', 'tool.committed', 'tool.verified', 'run.finished'
                    )),
                    resource_scope_json {$scope},
                    key_id varchar(128),
                    encrypted_payload {$binary},
                    dedupe_key varchar(64),
                    created_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (session_id, seq),
                    CHECK ((key_id IS NULL) = (encrypted_payload IS NULL))
                )
                SQL);
            $connection->statement("CREATE INDEX {$this->idx('ai_chat_events_run')} ON {$events} (run_id, seq)");
            $connection->statement("CREATE UNIQUE INDEX {$this->idx('ai_chat_events_dedupe')} ON {$events} (session_id, run_id, event_type, dedupe_key) WHERE run_id IS NOT NULL AND dedupe_key IS NOT NULL");

            $connection->statement(<<<SQL
                CREATE TABLE {$calls} (
                    run_id {$uuid} NOT NULL REFERENCES {$runs}(run_id) ON DELETE CASCADE,
                    call_id {$opaque} NOT NULL CHECK ({$opaqueLength('call_id')}),
                    step_id integer NOT NULL CHECK (step_id > 0),
                    tool_name varchar(128) NOT NULL CHECK (length(tool_name) BETWEEN 1 AND 128),
                    tool_version varchar(32) NOT NULL CHECK (length(tool_version) BETWEEN 1 AND 32),
                    input_digest {$binary} NOT NULL CHECK ({$bytes}(input_digest) = 32),
                    state varchar(20) NOT NULL DEFAULT 'requested' CHECK (state IN (
                        'requested', 'awaiting_approval', 'dispatched', 'committed', 'verified', 'rejected', 'failed'
                    )),
                    proposal_id {$uuid} REFERENCES {$proposals}(proposal_id) ON DELETE RESTRICT,
                    command_id {$opaque} CHECK ({$opaqueLength('command_id')}),
                    receipt_id {$opaque} CHECK ({$opaqueLength('receipt_id')}),
                    lease_token {$uuid},
                    lease_until {$stamp},
                    created_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (run_id, call_id),
                    FOREIGN KEY (run_id, step_id) REFERENCES {$steps}(run_id, step_id) ON DELETE CASCADE,
                    CHECK ((lease_token IS NULL) = (lease_until IS NULL))
                )
                SQL);
            $connection->statement("CREATE INDEX {$this->idx('ai_tool_calls_lease')} ON {$calls} (lease_until, run_id, call_id) WHERE lease_until IS NOT NULL");
            $connection->statement("CREATE INDEX {$this->idx('ai_tool_calls_proposal_fk_idx')} ON {$calls} (proposal_id)");
            $connection->statement("CREATE INDEX {$this->idx('ai_tool_calls_step_fk_idx')} ON {$calls} (run_id, step_id)");
            $this->upgradeChatMemoryAndThreads();
        });
    }

    public function createChannelTables(): void
    {
        $this->db->transaction(function (): void {
            $connection = $this->db->connection();
            $pgsql = $this->db->driver() === 'pgsql';
            if ($pgsql) {
                $connection->statement("SET LOCAL lock_timeout = '2s'");
                $connection->statement("SET LOCAL statement_timeout = '15s'");
            }

            $links = $this->q('ai_channel_sessions');
            $sessions = $this->q('ai_chat_sessions');
            $uuid = $pgsql ? 'uuid' : 'text';
            $stamp = $pgsql ? 'timestamptz' : 'text';
            $opaque = $pgsql ? 'varchar(255) COLLATE "C"' : 'text COLLATE BINARY';
            $opaqueLength = static fn (string $column): string => $pgsql
                ? "octet_length({$column}) BETWEEN 1 AND 255"
                : "length(CAST({$column} AS blob)) BETWEEN 1 AND 255";

            $connection->statement(<<<SQL
                CREATE TABLE {$links} (
                    tenant_id {$opaque} NOT NULL CHECK ({$opaqueLength('tenant_id')}),
                    project_scope {$opaque} NOT NULL CHECK ({$opaqueLength('project_scope')}),
                    channel varchar(64) NOT NULL CHECK (channel <> ''),
                    external_session_id {$opaque} NOT NULL CHECK ({$opaqueLength('external_session_id')}),
                    owner_subject {$opaque} NOT NULL CHECK ({$opaqueLength('owner_subject')}),
                    chat_session_id {$uuid} NOT NULL REFERENCES {$sessions}(session_id) ON DELETE CASCADE,
                    created_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (tenant_id, project_scope, channel, external_session_id)
                )
                SQL);
            $connection->statement("CREATE INDEX {$this->idx('ai_channel_sessions_chat_fk_idx')} ON {$links} (chat_session_id)");
        });
    }

    public function dropChannelTables(): void
    {
        $this->db->transaction(function (): void {
            if ($this->db->driver() === 'pgsql') {
                $this->db->connection()->statement("SET LOCAL lock_timeout = '2s'");
                $this->db->connection()->statement("SET LOCAL statement_timeout = '15s'");
            }
            $this->db->connection()->statement("DROP TABLE IF EXISTS {$this->q('ai_channel_sessions')}");
        });
    }

    public function dropChatTables(): void
    {
        $this->db->transaction(function (): void {
            if ($this->db->driver() === 'pgsql') {
                $this->db->connection()->statement("SET LOCAL lock_timeout = '2s'");
                $this->db->connection()->statement("SET LOCAL statement_timeout = '15s'");
            }
            foreach (['ai_tool_calls', 'ai_chat_rules', 'ai_chat_summaries', 'ai_chat_events', 'ai_chat_messages', 'ai_chat_sessions'] as $entity) {
                $this->db->connection()->statement("DROP TABLE IF EXISTS {$this->q($entity)}");
            }
        });
    }

    public function allowRangeTokens(): void
    {
        $this->migrateRangeTokens(allow: true);
    }

    public function addHostPolicyRevision(): void
    {
        $schema = $this->db->connection()->getSchemaBuilder();
        foreach ([self::READ_TOKENS, 'ai_proposals'] as $logical) {
            $table = $this->db->table($logical);
            if (! $schema->hasColumn($table, 'host_policy_revision')) {
                $schema->table($table, static function (Blueprint $columns): void {
                    $columns->text('host_policy_revision')->nullable();
                });
            }
        }
    }

    public function dropHostPolicyRevision(): void
    {
        $schema = $this->db->connection()->getSchemaBuilder();
        foreach ([self::READ_TOKENS, 'ai_proposals'] as $logical) {
            $table = $this->db->table($logical);
            if ($schema->hasColumn($table, 'host_policy_revision')) {
                $schema->table($table, static function (Blueprint $columns): void {
                    $columns->dropColumn('host_policy_revision');
                });
            }
        }
    }

    public function removeRangeTokens(): void
    {
        $conn = $this->db->connection();
        if ($conn->getDriverName() !== 'pgsql' && ! $conn->getSchemaBuilder()->hasTable($this->db->table(self::READ_TOKENS))) {
            return;
        }
        $this->migrateRangeTokens(allow: false);
    }

    public function expandOfficeTypesAndSelectors(): void
    {
        $this->db->transaction(function (): void {
            $conn = $this->db->connection();
            $readTokens = $this->q(self::READ_TOKENS);
            $searchItems = $this->q('ai_search_items');
            $searchPages = $this->q('ai_search_pages');

            if ($conn->getDriverName() === 'pgsql') {
                $conn->statement("LOCK TABLE {$readTokens} IN ACCESS EXCLUSIVE MODE");
                $conn->statement("LOCK TABLE {$searchItems} IN ACCESS EXCLUSIVE MODE");

                $this->replacePostgresSingleColumnCheck(
                    $conn,
                    $readTokens,
                    'selector_kind',
                    'ALTER COLUMN selector_kind TYPE varchar(64)',
                    'octet_length(selector_kind) BETWEEN 1 AND 64',
                );
                $this->replacePostgresSingleColumnCheck(
                    $conn,
                    $searchItems,
                    'resource_type',
                    'ALTER COLUMN resource_type TYPE varchar(32)',
                    'resource_type IN ('.self::EXPANDED_RESOURCE_TYPES.')',
                );

                return;
            }

            if ($conn->getDriverName() !== 'sqlite') {
                throw new RuntimeException('Office schema expansion requires PostgreSQL or SQLite.');
            }

            $this->rebuildSqliteExpandedReadTokens($conn, $readTokens, widened: true);
            $this->rebuildSqliteSearchItems($conn, $searchItems, $searchPages, self::EXPANDED_RESOURCE_TYPES);
        });
    }

    public function revertOfficeTypesAndSelectors(): void
    {
        $this->db->transaction(function (): void {
            $conn = $this->db->connection();
            $readTokens = $this->q(self::READ_TOKENS);
            $searchItems = $this->q('ai_search_items');
            $searchPages = $this->q('ai_search_pages');

            if ($conn->getDriverName() === 'pgsql') {
                $conn->statement("LOCK TABLE {$readTokens} IN ACCESS EXCLUSIVE MODE");
                $conn->statement("LOCK TABLE {$searchItems} IN ACCESS EXCLUSIVE MODE");

                if ($this->db->query(self::READ_TOKENS)->whereNotIn('selector_kind', ['text_outline', 'text_block', 'sheet_catalog', 'sheet_table', 'sheet_range'])->exists()) {
                    throw new RuntimeException('Cannot downgrade selector_kind while extended read tokens exist.');
                }
                if ($this->db->query('ai_search_items')->whereNotIn('resource_type', ['text', 'sheet'])->exists()) {
                    throw new RuntimeException('Cannot downgrade resource_type while extended search items exist.');
                }

                $this->replacePostgresSingleColumnCheck(
                    $conn,
                    $readTokens,
                    'selector_kind',
                    'ALTER COLUMN selector_kind TYPE varchar(16)',
                    'selector_kind IN ('.self::RANGE_TOKEN_KINDS.')',
                );
                $this->replacePostgresSingleColumnCheck(
                    $conn,
                    $searchItems,
                    'resource_type',
                    'ALTER COLUMN resource_type TYPE varchar(8)',
                    'resource_type IN ('.self::LEGACY_RESOURCE_TYPES.')',
                );

                return;
            }

            if ($conn->getDriverName() !== 'sqlite') {
                throw new RuntimeException('Office schema downgrade requires PostgreSQL or SQLite.');
            }

            if ($conn->getSchemaBuilder()->hasTable($this->db->table(self::READ_TOKENS))) {
                if ($this->db->query(self::READ_TOKENS)->whereNotIn('selector_kind', ['text_outline', 'text_block', 'sheet_catalog', 'sheet_table', 'sheet_range'])->exists()) {
                    throw new RuntimeException('Cannot downgrade selector_kind while extended read tokens exist.');
                }
                $this->rebuildSqliteExpandedReadTokens($conn, $readTokens, widened: false);
            }
            if ($conn->getSchemaBuilder()->hasTable($this->db->table('ai_search_items'))) {
                if ($this->db->query('ai_search_items')->whereNotIn('resource_type', ['text', 'sheet'])->exists()) {
                    throw new RuntimeException('Cannot downgrade resource_type while extended search items exist.');
                }
                $this->rebuildSqliteSearchItems($conn, $searchItems, $searchPages, self::LEGACY_RESOURCE_TYPES);
            }
        });
    }

    private function replacePostgresSingleColumnCheck(
        Connection $conn,
        string $table,
        string $column,
        string $alterTypeSql,
        string $checkSql,
    ): void {
        $checks = $conn->select(<<<'SQL'
            SELECT pg_catalog.quote_ident(c.conname) AS name
            FROM pg_catalog.pg_constraint c
            JOIN pg_catalog.pg_attribute a ON a.attrelid = c.conrelid
            WHERE c.conrelid = pg_catalog.to_regclass(?)
              AND c.contype = 'c'
              AND a.attname = ? AND c.conkey = ARRAY[a.attnum]
            SQL, [$table, $column], useReadPdo: false);

        $dropClauses = [];
        $constraintName = null;
        foreach ($checks as $check) {
            if (is_object($check) && is_string($check->name ?? null)) {
                $constraintName ??= $check->name;
                $dropClauses[] = "DROP CONSTRAINT {$check->name}";
            }
        }
        $constraintName ??= $this->db->connection()->getQueryGrammar()->wrap($column.'_check');

        $clauses = [...$dropClauses, $alterTypeSql, "ADD CONSTRAINT {$constraintName} CHECK ({$checkSql})"];
        $conn->statement("ALTER TABLE {$table} ".implode(', ', $clauses));
    }

    private function rebuildSqliteExpandedReadTokens(Connection $conn, string $table, bool $widened): void
    {
        $physical = $conn->getTablePrefix().$this->db->table(self::READ_TOKENS);
        $hasHostRev = $conn->getSchemaBuilder()->hasColumn($this->db->table(self::READ_TOKENS), 'host_policy_revision');
        $schemaObjects = $conn->select(
            "SELECT sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('index', 'trigger') AND sql IS NOT NULL ORDER BY type, name",
            [$physical],
            useReadPdo: false,
        );

        $temporary = $this->q('ai_read_tokens_expanded_upgrade');
        $selectorCheck = $widened
            ? 'length(CAST(selector_kind AS BLOB)) BETWEEN 1 AND 64'
            : 'selector_kind IN ('.self::RANGE_TOKEN_KINDS.')';
        $hostRevColumn = $hasHostRev ? ",\n            host_policy_revision text" : '';
        $columns = 'token_hash, tenant_id, project_scope, effective_subject, resource_id, selector_kind, '
            .'source_generation, source_position, schema_revision, complete_scope, issued_at, expires_at, '
            .'key_id, encrypted_selector_dependencies'.($hasHostRev ? ', host_policy_revision' : '');

        $conn->statement(<<<SQL
        CREATE TABLE {$temporary} (
            token_hash blob PRIMARY KEY CHECK (length(CAST(token_hash AS BLOB)) = 32),
            tenant_id text NOT NULL CHECK (length(CAST(tenant_id AS BLOB)) BETWEEN 1 AND 255),
            project_scope text NOT NULL CHECK (length(CAST(project_scope AS BLOB)) BETWEEN 1 AND 255),
            effective_subject text NOT NULL CHECK (length(CAST(effective_subject AS BLOB)) BETWEEN 1 AND 255),
            resource_id text NOT NULL CHECK (length(CAST(resource_id AS BLOB)) BETWEEN 1 AND 255),
            selector_kind text NOT NULL CHECK ({$selectorCheck}),
            source_generation integer NOT NULL CHECK (source_generation BETWEEN 0 AND 9007199254740991),
            source_position integer NOT NULL CHECK (source_position BETWEEN 0 AND 9007199254740991),
            schema_revision text NOT NULL CHECK (schema_revision <> ''),
            complete_scope integer NOT NULL,
            issued_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at text NOT NULL CHECK (expires_at > issued_at),
            key_id text NOT NULL CHECK (key_id <> ''),
            encrypted_selector_dependencies blob NOT NULL CHECK (length(CAST(encrypted_selector_dependencies AS BLOB)) > 0){$hostRevColumn}
        )
        SQL);
        $conn->statement("INSERT INTO {$temporary} ({$columns}) SELECT {$columns} FROM {$table}");
        $conn->statement("DROP TABLE {$table}");
        $conn->statement("ALTER TABLE {$temporary} RENAME TO {$table}");
        foreach ($schemaObjects as $object) {
            if (is_object($object) && is_string($object->sql ?? null)) {
                $conn->statement($object->sql);
            }
        }
    }

    private function rebuildSqliteSearchItems(Connection $conn, string $table, string $searchPages, string $resourceTypes): void
    {
        $physical = $conn->getTablePrefix().$this->db->table('ai_search_items');
        $schemaObjects = $conn->select(
            "SELECT sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('index', 'trigger') AND sql IS NOT NULL ORDER BY type, name",
            [$physical],
            useReadPdo: false,
        );

        $temporary = $this->q('ai_search_items_expanded_upgrade');
        $conn->statement(<<<SQL
        CREATE TABLE {$temporary} (
            snapshot_id text NOT NULL REFERENCES {$searchPages}(snapshot_id) ON DELETE CASCADE,
            ordinal integer NOT NULL CHECK (ordinal >= 0),
            resource_id text NOT NULL CHECK (length(CAST(resource_id AS BLOB)) BETWEEN 1 AND 255),
            resource_type text NOT NULL CHECK (resource_type IN ({$resourceTypes})),
            PRIMARY KEY (snapshot_id, ordinal),
            UNIQUE (snapshot_id, resource_id)
        )
        SQL);
        $conn->statement("INSERT INTO {$temporary} (snapshot_id, ordinal, resource_id, resource_type) SELECT snapshot_id, ordinal, resource_id, resource_type FROM {$table}");
        $conn->statement("DROP TABLE {$table}");
        $conn->statement("ALTER TABLE {$temporary} RENAME TO {$table}");
        foreach ($schemaObjects as $object) {
            if (is_object($object) && is_string($object->sql ?? null)) {
                $conn->statement($object->sql);
            }
        }
    }

    private function migrateRangeTokens(bool $allow): void
    {
        $conn = $this->db->connection();
        $table = $this->q(self::READ_TOKENS);
        $conn->beginTransaction();
        try {
            if ($conn->getDriverName() === 'pgsql') {
                $conn->statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
            }

            if (! $allow && $this->db->query(self::READ_TOKENS)->where('selector_kind', 'sheet_range')->exists()) {
                throw new RuntimeException('Cannot downgrade read tokens while sheet_range tokens exist. Disable issuance and let retention remove expired tokens.');
            }

            $kinds = $allow ? self::RANGE_TOKEN_KINDS : self::LEGACY_TOKEN_KINDS;
            match ($conn->getDriverName()) {
                'pgsql' => $this->changePostgresTokenCheck($conn, $table, $kinds),
                'sqlite' => $this->rebuildSqliteReadTokens($conn, $table, $kinds),
                default => throw new RuntimeException('Read token migration requires PostgreSQL or SQLite.'),
            };
            $conn->commit();
        } catch (Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    private function changePostgresTokenCheck(Connection $conn, string $table, string $kinds): void
    {
        $checks = $conn->select(<<<'SQL'
            SELECT pg_catalog.quote_ident(c.conname) AS name,
                   pg_catalog.pg_get_expr(c.conbin, c.conrelid) AS expression
            FROM pg_catalog.pg_constraint c
            JOIN pg_catalog.pg_attribute a ON a.attrelid = c.conrelid
            WHERE c.conrelid = pg_catalog.to_regclass(?)
              AND c.contype = 'c' AND c.convalidated AND c.conenforced
              AND a.attname = 'selector_kind' AND c.conkey = ARRAY[a.attnum]
            SQL, [$table], useReadPdo: false);

        $check = $checks[0] ?? null;
        if (count($checks) !== 1 || ! is_object($check) || ! is_string($check->name ?? null) || ! is_string($check->expression ?? null)) {
            throw new RuntimeException('Expected one validated selector_kind CHECK on ai_read_tokens.');
        }

        // PostgreSQL deparses IN on varchar as ANY over a cast array.
        preg_match('/\A\(\(selector_kind\)::text = ANY \((?:\(ARRAY\[([^\[\]]+)\]\)::text\[\]|ARRAY\[([^\[\]]+)\])\)\)\z/', $check->expression, $matches, PREG_UNMATCHED_AS_NULL);
        $choices = preg_replace("/(?<=')::(?:character varying|text)(?=,|$)/", '', $matches[1] ?? $matches[2] ?? '');
        if ($this->tokenCheckMatches($choices ?? '', $kinds)) {
            return;
        }

        $name = $check->name;
        $conn->statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}, ADD CONSTRAINT {$name} CHECK (selector_kind IN ({$kinds}))");
    }

    private function rebuildSqliteReadTokens(Connection $conn, string $table, string $kinds): void
    {
        $physical = $conn->getTablePrefix().$this->db->table(self::READ_TOKENS);
        $ddl = $conn->scalar("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$physical], useReadPdo: false);
        $checks = [];
        if (is_string($ddl)) {
            preg_match_all('/\bCHECK\s*\(\s*selector_kind\s+IN\s*\(([^()]*)\)\s*\)/i', $ddl, $checks);
        }

        if ($this->tokenCheckMatches(count($checks[1] ?? []) === 1 ? $checks[1][0] : '', $kinds)) {
            return;
        }

        // SQLite recreates the primary-key autoindex. Replay explicit indexes and triggers as defined.
        $schemaObjects = $conn->select(
            "SELECT sql FROM sqlite_master WHERE tbl_name = ? AND type IN ('index', 'trigger') AND sql IS NOT NULL ORDER BY type, name",
            [$physical],
            useReadPdo: false,
        );
        $temporary = $this->q('ai_read_tokens_range_upgrade');
        $columns = 'token_hash, tenant_id, project_scope, effective_subject, resource_id, selector_kind, '
            .'source_generation, source_position, schema_revision, complete_scope, issued_at, expires_at, '
            .'key_id, encrypted_selector_dependencies';

        $conn->statement($this->sqliteReadTokens($temporary, $kinds));
        $copied = $conn->affectingStatement("INSERT INTO {$temporary} ({$columns}) SELECT {$columns} FROM {$table}");
        if ($copied !== $this->db->query(self::READ_TOKENS)->count()) {
            throw new RuntimeException('Read token migration copied an unexpected number of rows.');
        }

        $conn->statement("DROP TABLE {$table}");
        $conn->statement("ALTER TABLE {$temporary} RENAME TO {$table}");
        foreach ($schemaObjects as $object) {
            if (! is_object($object) || ! is_string($object->sql ?? null)) {
                throw new RuntimeException('Read token migration encountered an invalid SQLite schema object.');
            }

            $conn->statement($object->sql);
        }
    }

    private function tokenCheckMatches(string $current, string $target): bool
    {
        $values = array_map(trim(...), explode(',', $current));
        sort($values);
        $legacy = explode(',', self::LEGACY_TOKEN_KINDS);
        $range = explode(',', self::RANGE_TOKEN_KINDS);
        sort($legacy);
        sort($range);
        if ($values !== $legacy && $values !== $range) {
            throw new RuntimeException('Unexpected selector_kind CHECK on ai_read_tokens.');
        }

        return $values === ($target === self::RANGE_TOKEN_KINDS ? $range : $legacy);
    }

    private function sqliteReadTokens(string $table, string $kinds): string
    {
        return <<<SQL
        CREATE TABLE {$table} (
            token_hash blob PRIMARY KEY CHECK (length(CAST(token_hash AS BLOB)) = 32),
            tenant_id text NOT NULL CHECK (length(CAST(tenant_id AS BLOB)) BETWEEN 1 AND 255),
            project_scope text NOT NULL CHECK (length(CAST(project_scope AS BLOB)) BETWEEN 1 AND 255),
            effective_subject text NOT NULL CHECK (length(CAST(effective_subject AS BLOB)) BETWEEN 1 AND 255),
            resource_id text NOT NULL CHECK (length(CAST(resource_id AS BLOB)) BETWEEN 1 AND 255),
            selector_kind text NOT NULL CHECK (selector_kind IN ({$kinds})),
            source_generation integer NOT NULL CHECK (source_generation BETWEEN 0 AND 9007199254740991),
            source_position integer NOT NULL CHECK (source_position BETWEEN 0 AND 9007199254740991),
            schema_revision text NOT NULL CHECK (schema_revision <> ''),
            complete_scope integer NOT NULL,
            issued_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at text NOT NULL CHECK (expires_at > issued_at),
            key_id text NOT NULL CHECK (key_id <> ''),
            encrypted_selector_dependencies blob NOT NULL CHECK (length(CAST(encrypted_selector_dependencies AS BLOB)) > 0)
        )
        SQL;
    }

    /** @return list<string> */
    private function pgsqlStatements(): array
    {
        $readTokens = $this->q(self::READ_TOKENS);
        $tokenKinds = self::RANGE_TOKEN_KINDS;
        $searchPages = $this->q('ai_search_pages');
        $searchItems = $this->q('ai_search_items');
        $proposals = $this->q('ai_proposals');
        $proposalPayloads = $this->q('ai_proposal_payloads');
        $ownerRoutes = $this->q('ai_owner_routes');
        $dispatches = $this->q('ai_dispatches');
        $runs = $this->q('ai_runs');
        $runInputs = $this->q('ai_run_inputs');
        $runSteps = $this->q('ai_run_steps');

        return [
            <<<SQL
            CREATE TABLE {$readTokens} (
                token_hash bytea PRIMARY KEY CHECK (octet_length(token_hash) = 32),
                tenant_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(tenant_id) BETWEEN 1 AND 255),
                project_scope varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(project_scope) BETWEEN 1 AND 255),
                effective_subject varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(effective_subject) BETWEEN 1 AND 255),
                resource_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(resource_id) BETWEEN 1 AND 255),
                selector_kind varchar(16) NOT NULL CHECK (selector_kind IN ({$tokenKinds})),
                source_generation bigint NOT NULL CHECK (source_generation BETWEEN 0 AND 9007199254740991),
                source_position bigint NOT NULL CHECK (source_position BETWEEN 0 AND 9007199254740991),
                schema_revision varchar(128) NOT NULL CHECK (schema_revision <> ''),
                complete_scope boolean NOT NULL,
                issued_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at timestamptz NOT NULL CHECK (expires_at > issued_at),
                key_id varchar(128) NOT NULL CHECK (key_id <> ''),
                encrypted_selector_dependencies bytea NOT NULL CHECK (octet_length(encrypted_selector_dependencies) > 0)
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_read_tokens_expiry')} ON {$readTokens} (expires_at)",
            <<<SQL
            CREATE TABLE {$searchPages} (
                snapshot_id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(tenant_id) BETWEEN 1 AND 255),
                project_scope varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(project_scope) BETWEEN 1 AND 255),
                effective_subject varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(effective_subject) BETWEEN 1 AND 255),
                query_hash bytea NOT NULL CHECK (octet_length(query_hash) = 32),
                sort_version integer NOT NULL CHECK (sort_version > 0),
                issued_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at timestamptz NOT NULL CHECK (expires_at > issued_at)
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_search_pages_expiry')} ON {$searchPages} (expires_at)",
            <<<SQL
            CREATE TABLE {$searchItems} (
                snapshot_id uuid NOT NULL REFERENCES {$searchPages}(snapshot_id) ON DELETE CASCADE,
                ordinal integer NOT NULL CHECK (ordinal >= 0),
                resource_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(resource_id) BETWEEN 1 AND 255),
                resource_type varchar(8) NOT NULL CHECK (resource_type IN ('text','sheet')),
                PRIMARY KEY (snapshot_id, ordinal),
                UNIQUE (snapshot_id, resource_id)
            )
            SQL,
            <<<SQL
            CREATE TABLE {$proposals} (
                proposal_id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(tenant_id) BETWEEN 1 AND 255),
                project_scope varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(project_scope) BETWEEN 1 AND 255),
                effective_subject varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(effective_subject) BETWEEN 1 AND 255),
                resource_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(resource_id) BETWEEN 1 AND 255),
                command_name varchar(128) NOT NULL CHECK (command_name <> ''),
                read_token_hash bytea NOT NULL CHECK (octet_length(read_token_hash) = 32),
                base_generation bigint NOT NULL CHECK (base_generation BETWEEN 0 AND 9007199254740991),
                base_position bigint NOT NULL CHECK (base_position BETWEEN 0 AND 9007199254740991),
                policy_revision varchar(128) NOT NULL CHECK (policy_revision <> ''),
                schema_revision varchar(128) NOT NULL CHECK (schema_revision <> ''),
                digest bytea NOT NULL CHECK (octet_length(digest) = 32),
                approval_mode varchar(12) NOT NULL CHECK (approval_mode IN ('automatic','human')),
                decision varchar(12) NOT NULL CHECK (decision IN ('pending','approved','rejected')),
                approver_subject varchar(255) COLLATE "C" CHECK (octet_length(approver_subject) BETWEEN 1 AND 255),
                decided_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at timestamptz NOT NULL CHECK (expires_at > created_at),
                CHECK ((approval_mode = 'automatic' AND decision = 'approved' AND approver_subject IS NULL AND decided_at IS NULL)
                    OR (approval_mode = 'human' AND ((decision = 'pending' AND approver_subject IS NULL AND decided_at IS NULL)
                    OR (decision IN ('approved','rejected') AND approver_subject IS NOT NULL AND decided_at IS NOT NULL)))),
                UNIQUE (tenant_id, project_scope, effective_subject, resource_id, proposal_id)
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_proposals_scope_list')} ON {$proposals} (tenant_id, project_scope, effective_subject, decision, created_at, proposal_id)",
            "CREATE INDEX {$this->idx('ai_proposals_expiry')} ON {$proposals} (expires_at)",
            <<<SQL
            CREATE TABLE {$proposalPayloads} (
                proposal_id uuid PRIMARY KEY REFERENCES {$proposals}(proposal_id) ON DELETE CASCADE,
                key_id varchar(128) NOT NULL CHECK (key_id <> ''),
                encrypted_plan bytea NOT NULL CHECK (octet_length(encrypted_plan) > 0)
            )
            SQL,
            <<<SQL
            CREATE TABLE {$ownerRoutes} (
                tenant_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(tenant_id) BETWEEN 1 AND 255),
                project_scope varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(project_scope) BETWEEN 1 AND 255),
                effective_subject varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(effective_subject) BETWEEN 1 AND 255),
                resource_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(resource_id) BETWEEN 1 AND 255),
                command_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(command_id) BETWEEN 1 AND 255),
                proposal_id uuid NOT NULL UNIQUE,
                request_fingerprint bytea NOT NULL CHECK (octet_length(request_fingerprint) = 32),
                owner_key varchar(128) NOT NULL CHECK (owner_key <> ''),
                receipt_id varchar(255) COLLATE "C" CHECK (octet_length(receipt_id) BETWEEN 1 AND 255),
                created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                dedupe_until timestamptz NOT NULL CHECK (dedupe_until > created_at),
                PRIMARY KEY (tenant_id, project_scope, effective_subject, resource_id, command_id),
                FOREIGN KEY (tenant_id, project_scope, effective_subject, resource_id, proposal_id)
                    REFERENCES {$proposals}(tenant_id, project_scope, effective_subject, resource_id, proposal_id) ON DELETE RESTRICT
            )
            SQL,
            "CREATE UNIQUE INDEX {$this->idx('ai_routes_by_receipt')} ON {$ownerRoutes} (tenant_id, project_scope, effective_subject, resource_id, receipt_id) WHERE receipt_id IS NOT NULL",
            "CREATE INDEX {$this->idx('ai_routes_dedupe_until')} ON {$ownerRoutes} (dedupe_until)",
            "CREATE INDEX {$this->idx('ai_owner_routes_proposal_fk_idx')} ON {$ownerRoutes} (tenant_id, project_scope, effective_subject, resource_id, proposal_id)",
            <<<SQL
            CREATE TABLE {$dispatches} (
                event_id uuid PRIMARY KEY DEFAULT uuidv7(),
                proposal_id uuid NOT NULL UNIQUE REFERENCES {$ownerRoutes}(proposal_id) ON DELETE RESTRICT,
                state varchar(12) NOT NULL DEFAULT 'ready' CHECK (state IN ('ready','leased','delivered','exhausted')),
                last_error varchar(64),
                attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                available_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                lease_token uuid,
                lease_until timestamptz,
                CHECK ((state = 'leased' AND lease_token IS NOT NULL AND lease_until IS NOT NULL)
                    OR (state <> 'leased' AND lease_token IS NULL AND lease_until IS NULL))
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_dispatches_ready')} ON {$dispatches} (available_at, event_id) WHERE state = 'ready'",
            "CREATE INDEX {$this->idx('ai_dispatches_lease')} ON {$dispatches} (lease_until, event_id) WHERE state = 'leased'",
            <<<SQL
            CREATE TABLE {$runs} (
                run_id uuid PRIMARY KEY DEFAULT uuidv7(),
                tenant_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(tenant_id) BETWEEN 1 AND 255),
                project_scope varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(project_scope) BETWEEN 1 AND 255),
                effective_subject varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(effective_subject) BETWEEN 1 AND 255),
                channel varchar(64) NOT NULL CHECK (channel <> ''),
                source_event_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(source_event_id) BETWEEN 1 AND 255),
                profile_revision varchar(128) NOT NULL CHECK (profile_revision <> ''),
                state varchar(24) NOT NULL DEFAULT 'queued' CHECK (state IN ('queued','running','awaiting_approval','partially_applied','completed','rejected','reconcile')),
                completion_contract varchar(64) NOT NULL DEFAULT 'legacy' CHECK (completion_contract <> ''),
                completion_target_count integer,
                completion_target_hash char(64),
                created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                worker_managed boolean NOT NULL DEFAULT FALSE,
                next_attempt_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                lease_token uuid,
                lease_until timestamptz,
                CHECK ((lease_token IS NULL) = (lease_until IS NULL)),
                UNIQUE (tenant_id, project_scope, effective_subject, channel, source_event_id)
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_runs_ready')} ON {$runs} (next_attempt_at, run_id) WHERE state IN ('queued','running','partially_applied','reconcile')",
            "CREATE INDEX {$this->idx('ai_runs_lease')} ON {$runs} (lease_until, run_id) WHERE lease_until IS NOT NULL",
            <<<SQL
            CREATE TABLE {$runInputs} (
                run_id uuid PRIMARY KEY REFERENCES {$runs}(run_id) ON DELETE CASCADE,
                key_id varchar(128) NOT NULL CHECK (key_id <> ''),
                encrypted_request bytea NOT NULL CHECK (octet_length(encrypted_request) > 0),
                expires_at timestamptz NOT NULL
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_run_inputs_expiry')} ON {$runInputs} (expires_at)",
            <<<SQL
            CREATE TABLE {$runSteps} (
                run_id uuid NOT NULL REFERENCES {$runs}(run_id) ON DELETE CASCADE,
                step_id integer NOT NULL CHECK (step_id > 0),
                operation varchar(32) NOT NULL CHECK (operation IN ('office.search','office.read','office.describe','office.prepare','office.commit','office.status','office.verify')),
                resource_id varchar(255) COLLATE "C" CHECK (octet_length(resource_id) BETWEEN 1 AND 255),
                proposal_id uuid,
                command_id varchar(255) COLLATE "C" CHECK (octet_length(command_id) BETWEEN 1 AND 255),
                receipt_id varchar(255) COLLATE "C" CHECK (octet_length(receipt_id) BETWEEN 1 AND 255),
                executor_action_key varchar(255) COLLATE "C" CHECK (octet_length(executor_action_key) BETWEEN 1 AND 255),
                state varchar(16) NOT NULL CHECK (state IN ('pending','dispatched','waiting','verified','failed','finished')),
                input_tokens bigint CHECK (input_tokens >= 0),
                output_tokens bigint CHECK (output_tokens >= 0),
                response_bytes bigint CHECK (response_bytes >= 0),
                latency_ms bigint CHECK (latency_ms >= 0),
                safe_error varchar(64),
                created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
                key_id varchar(128),
                encrypted_resume_input bytea,
                encrypted_compact_result bytea,
                CHECK ((key_id IS NULL) = (encrypted_resume_input IS NULL AND encrypted_compact_result IS NULL)),
                PRIMARY KEY (run_id, step_id)
            )
            SQL,
            "CREATE UNIQUE INDEX {$this->idx('ai_steps_action_key')} ON {$runSteps} (run_id, executor_action_key) WHERE executor_action_key IS NOT NULL",
            "CREATE INDEX {$this->idx('ai_run_steps_proposal')} ON {$runSteps} (proposal_id)",
        ];
    }

    /** @return list<string> */
    private function sqliteStatements(): array
    {
        $readTokens = $this->q(self::READ_TOKENS);
        $searchPages = $this->q('ai_search_pages');
        $searchItems = $this->q('ai_search_items');
        $proposals = $this->q('ai_proposals');
        $proposalPayloads = $this->q('ai_proposal_payloads');
        $ownerRoutes = $this->q('ai_owner_routes');
        $dispatches = $this->q('ai_dispatches');
        $runs = $this->q('ai_runs');
        $runInputs = $this->q('ai_run_inputs');
        $runSteps = $this->q('ai_run_steps');

        return [
            $this->sqliteReadTokens($readTokens, self::RANGE_TOKEN_KINDS),
            "CREATE INDEX {$this->idx('ai_read_tokens_expiry')} ON {$readTokens} (expires_at)",
            <<<SQL
            CREATE TABLE {$searchPages} (
                snapshot_id text PRIMARY KEY,
                tenant_id text NOT NULL CHECK (length(CAST(tenant_id AS BLOB)) BETWEEN 1 AND 255),
                project_scope text NOT NULL CHECK (length(CAST(project_scope AS BLOB)) BETWEEN 1 AND 255),
                effective_subject text NOT NULL CHECK (length(CAST(effective_subject AS BLOB)) BETWEEN 1 AND 255),
                query_hash blob NOT NULL CHECK (length(CAST(query_hash AS BLOB)) = 32),
                sort_version integer NOT NULL CHECK (sort_version > 0),
                issued_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at text NOT NULL CHECK (expires_at > issued_at)
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_search_pages_expiry')} ON {$searchPages} (expires_at)",
            <<<SQL
            CREATE TABLE {$searchItems} (
                snapshot_id text NOT NULL REFERENCES {$searchPages}(snapshot_id) ON DELETE CASCADE,
                ordinal integer NOT NULL CHECK (ordinal >= 0),
                resource_id text NOT NULL CHECK (length(CAST(resource_id AS BLOB)) BETWEEN 1 AND 255),
                resource_type text NOT NULL CHECK (resource_type IN ('text','sheet')),
                PRIMARY KEY (snapshot_id, ordinal),
                UNIQUE (snapshot_id, resource_id)
            )
            SQL,
            <<<SQL
            CREATE TABLE {$proposals} (
                proposal_id text PRIMARY KEY,
                tenant_id text NOT NULL CHECK (length(CAST(tenant_id AS BLOB)) BETWEEN 1 AND 255),
                project_scope text NOT NULL CHECK (length(CAST(project_scope AS BLOB)) BETWEEN 1 AND 255),
                effective_subject text NOT NULL CHECK (length(CAST(effective_subject AS BLOB)) BETWEEN 1 AND 255),
                resource_id text NOT NULL CHECK (length(CAST(resource_id AS BLOB)) BETWEEN 1 AND 255),
                command_name text NOT NULL CHECK (command_name <> ''),
                read_token_hash blob NOT NULL CHECK (length(CAST(read_token_hash AS BLOB)) = 32),
                base_generation integer NOT NULL CHECK (base_generation BETWEEN 0 AND 9007199254740991),
                base_position integer NOT NULL CHECK (base_position BETWEEN 0 AND 9007199254740991),
                policy_revision text NOT NULL CHECK (policy_revision <> ''),
                schema_revision text NOT NULL CHECK (schema_revision <> ''),
                digest blob NOT NULL CHECK (length(CAST(digest AS BLOB)) = 32),
                approval_mode text NOT NULL CHECK (approval_mode IN ('automatic','human')),
                decision text NOT NULL CHECK (decision IN ('pending','approved','rejected')),
                approver_subject text CHECK (approver_subject IS NULL OR length(CAST(approver_subject AS BLOB)) BETWEEN 1 AND 255),
                decided_at text,
                created_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
                expires_at text NOT NULL CHECK (expires_at > created_at),
                CHECK ((approval_mode = 'automatic' AND decision = 'approved' AND approver_subject IS NULL AND decided_at IS NULL)
                    OR (approval_mode = 'human' AND ((decision = 'pending' AND approver_subject IS NULL AND decided_at IS NULL)
                    OR (decision IN ('approved','rejected') AND approver_subject IS NOT NULL AND decided_at IS NOT NULL)))),
                UNIQUE (tenant_id, project_scope, effective_subject, resource_id, proposal_id)
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_proposals_scope_list')} ON {$proposals} (tenant_id, project_scope, effective_subject, decision, created_at, proposal_id)",
            "CREATE INDEX {$this->idx('ai_proposals_expiry')} ON {$proposals} (expires_at)",
            <<<SQL
            CREATE TABLE {$proposalPayloads} (
                proposal_id text PRIMARY KEY REFERENCES {$proposals}(proposal_id) ON DELETE CASCADE,
                key_id text NOT NULL CHECK (key_id <> ''),
                encrypted_plan blob NOT NULL CHECK (length(CAST(encrypted_plan AS BLOB)) > 0)
            )
            SQL,
            <<<SQL
            CREATE TABLE {$ownerRoutes} (
                tenant_id text NOT NULL CHECK (length(CAST(tenant_id AS BLOB)) BETWEEN 1 AND 255),
                project_scope text NOT NULL CHECK (length(CAST(project_scope AS BLOB)) BETWEEN 1 AND 255),
                effective_subject text NOT NULL CHECK (length(CAST(effective_subject AS BLOB)) BETWEEN 1 AND 255),
                resource_id text NOT NULL CHECK (length(CAST(resource_id AS BLOB)) BETWEEN 1 AND 255),
                command_id text NOT NULL CHECK (length(CAST(command_id AS BLOB)) BETWEEN 1 AND 255),
                proposal_id text NOT NULL UNIQUE,
                request_fingerprint blob NOT NULL CHECK (length(CAST(request_fingerprint AS BLOB)) = 32),
                owner_key text NOT NULL CHECK (owner_key <> ''),
                receipt_id text CHECK (receipt_id IS NULL OR length(CAST(receipt_id AS BLOB)) BETWEEN 1 AND 255),
                created_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
                dedupe_until text NOT NULL CHECK (dedupe_until > created_at),
                PRIMARY KEY (tenant_id, project_scope, effective_subject, resource_id, command_id),
                FOREIGN KEY (tenant_id, project_scope, effective_subject, resource_id, proposal_id)
                    REFERENCES {$proposals}(tenant_id, project_scope, effective_subject, resource_id, proposal_id) ON DELETE RESTRICT
            )
            SQL,
            "CREATE UNIQUE INDEX {$this->idx('ai_routes_by_receipt')} ON {$ownerRoutes} (tenant_id, project_scope, effective_subject, resource_id, receipt_id) WHERE receipt_id IS NOT NULL",
            "CREATE INDEX {$this->idx('ai_routes_dedupe_until')} ON {$ownerRoutes} (dedupe_until)",
            "CREATE INDEX {$this->idx('ai_owner_routes_proposal_fk_idx')} ON {$ownerRoutes} (tenant_id, project_scope, effective_subject, resource_id, proposal_id)",
            <<<SQL
            CREATE TABLE {$dispatches} (
                event_id text PRIMARY KEY,
                proposal_id text NOT NULL UNIQUE REFERENCES {$ownerRoutes}(proposal_id) ON DELETE RESTRICT,
                state text NOT NULL DEFAULT 'ready' CHECK (state IN ('ready','leased','delivered','exhausted')),
                last_error varchar(64),
                attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
                available_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
                lease_token text,
                lease_until text,
                CHECK ((state = 'leased' AND lease_token IS NOT NULL AND lease_until IS NOT NULL)
                    OR (state <> 'leased' AND lease_token IS NULL AND lease_until IS NULL))
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_dispatches_ready')} ON {$dispatches} (available_at, event_id) WHERE state = 'ready'",
            "CREATE INDEX {$this->idx('ai_dispatches_lease')} ON {$dispatches} (lease_until, event_id) WHERE state = 'leased'",
            <<<SQL
            CREATE TABLE {$runs} (
                run_id text PRIMARY KEY,
                tenant_id text NOT NULL CHECK (length(CAST(tenant_id AS BLOB)) BETWEEN 1 AND 255),
                project_scope text NOT NULL CHECK (length(CAST(project_scope AS BLOB)) BETWEEN 1 AND 255),
                effective_subject text NOT NULL CHECK (length(CAST(effective_subject AS BLOB)) BETWEEN 1 AND 255),
                channel text NOT NULL CHECK (channel <> ''),
                source_event_id text NOT NULL CHECK (length(CAST(source_event_id AS BLOB)) BETWEEN 1 AND 255),
                profile_revision text NOT NULL CHECK (profile_revision <> ''),
                state text NOT NULL DEFAULT 'queued' CHECK (state IN ('queued','running','awaiting_approval','partially_applied','completed','rejected','reconcile')),
                completion_contract text NOT NULL DEFAULT 'legacy' CHECK (completion_contract <> ''),
                completion_target_count integer,
                completion_target_hash text,
                created_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
                worker_managed boolean NOT NULL DEFAULT FALSE,
                next_attempt_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
                lease_token text,
                lease_until text,
                CHECK ((lease_token IS NULL) = (lease_until IS NULL)),
                UNIQUE (tenant_id, project_scope, effective_subject, channel, source_event_id)
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_runs_ready')} ON {$runs} (next_attempt_at, run_id) WHERE state IN ('queued','running','partially_applied','reconcile')",
            "CREATE INDEX {$this->idx('ai_runs_lease')} ON {$runs} (lease_until, run_id) WHERE lease_until IS NOT NULL",
            <<<SQL
            CREATE TABLE {$runInputs} (
                run_id text PRIMARY KEY REFERENCES {$runs}(run_id) ON DELETE CASCADE,
                key_id text NOT NULL CHECK (key_id <> ''),
                encrypted_request blob NOT NULL CHECK (length(CAST(encrypted_request AS BLOB)) > 0),
                expires_at text NOT NULL
            )
            SQL,
            "CREATE INDEX {$this->idx('ai_run_inputs_expiry')} ON {$runInputs} (expires_at)",
            <<<SQL
            CREATE TABLE {$runSteps} (
                run_id text NOT NULL REFERENCES {$runs}(run_id) ON DELETE CASCADE,
                step_id integer NOT NULL CHECK (step_id > 0),
                operation text NOT NULL CHECK (operation IN ('office.search','office.read','office.describe','office.prepare','office.commit','office.status','office.verify')),
                resource_id text CHECK (resource_id IS NULL OR length(CAST(resource_id AS BLOB)) BETWEEN 1 AND 255),
                proposal_id text,
                command_id text CHECK (command_id IS NULL OR length(CAST(command_id AS BLOB)) BETWEEN 1 AND 255),
                receipt_id text CHECK (receipt_id IS NULL OR length(CAST(receipt_id AS BLOB)) BETWEEN 1 AND 255),
                executor_action_key text CHECK (executor_action_key IS NULL OR length(CAST(executor_action_key AS BLOB)) BETWEEN 1 AND 255),
                state text NOT NULL CHECK (state IN ('pending','dispatched','waiting','verified','failed','finished')),
                input_tokens integer CHECK (input_tokens >= 0),
                output_tokens integer CHECK (output_tokens >= 0),
                response_bytes integer CHECK (response_bytes >= 0),
                latency_ms integer CHECK (latency_ms >= 0),
                safe_error text,
                created_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
                key_id text,
                encrypted_resume_input blob,
                encrypted_compact_result blob,
                CHECK ((key_id IS NULL) = (encrypted_resume_input IS NULL AND encrypted_compact_result IS NULL)),
                PRIMARY KEY (run_id, step_id)
            )
            SQL,
            "CREATE UNIQUE INDEX {$this->idx('ai_steps_action_key')} ON {$runSteps} (run_id, executor_action_key) WHERE executor_action_key IS NOT NULL",
            "CREATE INDEX {$this->idx('ai_run_steps_proposal')} ON {$runSteps} (proposal_id)",
        ];
    }

    private function q(string $logical): string
    {
        return $this->db->connection()->getQueryGrammar()->wrapTable($this->db->table($logical));
    }

    private function idx(string $suffix): string
    {
        $prefix = $this->db->table('');
        $raw = $prefix.$suffix;

        return $this->db->connection()->getQueryGrammar()->wrap($raw);
    }

    public function ensurePerformanceIndexes(): void
    {
        $connection = $this->db->connection();
        $schema = $connection->getSchemaBuilder();

        if ($schema->hasTable($this->db->table('ai_run_steps'))) {
            $runSteps = $this->q('ai_run_steps');
            $connection->statement("CREATE INDEX IF NOT EXISTS {$this->idx('ai_run_steps_proposal')} ON {$runSteps} (proposal_id)");
        }

        if ($schema->hasTable($this->db->table('ai_chat_sessions'))) {
            $sessions = $this->q('ai_chat_sessions');
            $connection->statement("CREATE INDEX IF NOT EXISTS {$this->idx('ai_chat_sessions_retention')} ON {$sessions} (retention_until)");
        }

        $eventsTable = $this->db->table('ai_chat_events');
        if ($schema->hasTable($eventsTable)) {
            $events = $this->q('ai_chat_events');
            if (! $schema->hasColumn($eventsTable, 'dedupe_key')) {
                $connection->statement("ALTER TABLE {$events} ADD COLUMN dedupe_key varchar(64)");
            }
            $connection->statement("CREATE UNIQUE INDEX IF NOT EXISTS {$this->idx('ai_chat_events_dedupe')} ON {$events} (session_id, run_id, event_type, dedupe_key) WHERE run_id IS NOT NULL AND dedupe_key IS NOT NULL");
        }
    }

    public function dropPerformanceIndexes(): void
    {
        $connection = $this->db->connection();
        $connection->statement("DROP INDEX IF EXISTS {$this->idx('ai_run_steps_proposal')}");
        $connection->statement("DROP INDEX IF EXISTS {$this->idx('ai_chat_sessions_retention')}");
        $connection->statement("DROP INDEX IF EXISTS {$this->idx('ai_chat_events_dedupe')}");
    }

    public function allowOpaqueChatResourceIds(): void
    {
        $connection = $this->db->connection();
        $driver = $connection->getDriverName();
        $table = $this->db->table('ai_chat_sessions');
        $schema = $connection->getSchemaBuilder();
        if (! in_array($driver, ['pgsql', 'sqlite'], true) || ! $schema->hasColumn($table, 'resource_id')) {
            return;
        }

        if ($driver === 'sqlite') {
            $this->ensureSqliteChatResourceLength($table);
        } elseif ($schema->getColumnType($table, 'resource_id') === 'uuid') {
            // PostgreSQL rebuilds dependent indexes with the new type and collation.
            $connection->statement(<<<SQL
                ALTER TABLE {$this->q('ai_chat_sessions')}
                    ALTER COLUMN resource_id TYPE varchar(255) COLLATE "C" USING resource_id::text,
                    ADD CHECK (octet_length(resource_id) BETWEEN 1 AND 255)
                SQL);
        }
        if (! $schema->hasIndex($table, $this->db->table('ai_chat_sessions_resource_scope'))) {
            $this->ensureChatResourceIndex();
        }
    }

    private function ensureSqliteChatResourceLength(string $table): void
    {
        $connection = $this->db->connection();
        $ddl = $connection->scalar(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$connection->getTablePrefix().$table],
            useReadPdo: false,
        );
        if (is_string($ddl) && str_contains($ddl, 'CHECK (length(CAST(resource_id AS blob)) BETWEEN 1 AND 255)')) {
            return;
        }

        // Guard older tables in place to preserve indexes and cascading child rows.
        foreach (['insert' => 'INSERT', 'update' => 'UPDATE OF resource_id'] as $name => $event) {
            $trigger = $this->idx("ai_chat_sessions_resource_id_{$name}_guard");
            $connection->statement(<<<SQL
                CREATE TRIGGER IF NOT EXISTS {$trigger}
                BEFORE {$event} ON {$this->q('ai_chat_sessions')}
                WHEN length(CAST(NEW.resource_id AS blob)) NOT BETWEEN 1 AND 255
                BEGIN
                    SELECT RAISE(ABORT, 'Chat resource_id must be 1 to 255 bytes');
                END
                SQL);
        }
    }

    private function ensureChatResourceIndex(): void
    {
        $sessions = $this->q('ai_chat_sessions');
        $this->db->connection()->statement("CREATE INDEX IF NOT EXISTS {$this->idx('ai_chat_sessions_resource_scope')} ON {$sessions} (tenant_id, project_scope, owner_subject, resource_id, state, last_activity_at DESC, session_id DESC)");
    }

    /**
     * Expand chat tables for personal doc-scoped threads, pinned rules, deterministic summaries,
     * provider/model preferences, consent binding, proposal apply links, and usage metadata.
     * Safe to run on both fresh and existing PostgreSQL/SQLite schemas (S21: host-invoked only).
     */
    public function upgradeChatMemoryAndThreads(): void
    {
        $connection = $this->db->connection();
        $schema = $connection->getSchemaBuilder();
        $pgsql = $this->db->driver() === 'pgsql';
        $sessionsTable = $this->db->table('ai_chat_sessions');
        if (! $schema->hasTable($sessionsTable)) {
            return;
        }
        $sessions = $this->q('ai_chat_sessions');
        $messagesTable = $this->db->table('ai_chat_messages');
        $messages = $this->q('ai_chat_messages');
        $rulesTable = $this->db->table('ai_chat_rules');
        $rules = $this->q('ai_chat_rules');
        $summariesTable = $this->db->table('ai_chat_summaries');
        $summaries = $this->q('ai_chat_summaries');

        $uuid = $pgsql ? 'uuid' : 'text';
        $stamp = $pgsql ? 'timestamptz' : 'text';
        $binary = $pgsql ? 'bytea' : 'blob';
        $opaque = $pgsql ? 'varchar(255) COLLATE "C"' : 'text COLLATE BINARY';
        $jsonType = $pgsql ? 'jsonb' : 'text';
        $boolType = $pgsql ? 'boolean' : 'integer';
        $boolTrue = $pgsql ? 'true' : '1';
        $bytes = $pgsql ? 'octet_length' : 'length';
        $opaqueLength = static fn (string $column): string => $pgsql
            ? "octet_length({$column}) BETWEEN 1 AND 255"
            : "length(CAST({$column} AS blob)) BETWEEN 1 AND 255";

        $sessionColumns = [
            'resource_id' => "{$opaque} NULL CHECK ({$opaqueLength('resource_id')})",
            'title' => ($pgsql ? 'varchar(160)' : 'text').' NULL',
            'client_request_id' => ($pgsql ? 'varchar(128)' : 'text').' NULL',
            'selected_provider' => ($pgsql ? 'varchar(64)' : 'text').' NULL',
            'selected_model' => ($pgsql ? 'varchar(128)' : 'text').' NULL',
            'consented_recipient' => ($pgsql ? 'varchar(128)' : 'text').' NULL',
            'last_activity_at' => $stamp.' NULL',
            'deleted_at' => $stamp.' NULL',
            'provider_conversation_id' => ($pgsql ? 'varchar(255)' : 'text').' NULL',
            'provider_cleanup_state' => ($pgsql ? 'varchar(32)' : 'text').' NULL',
        ];
        foreach ($sessionColumns as $col => $def) {
            if (! $schema->hasColumn($sessionsTable, $col)) {
                $connection->statement("ALTER TABLE {$sessions} ADD COLUMN {$col} {$def}");
                if ($col === 'last_activity_at') {
                    $connection->statement("UPDATE {$sessions} SET last_activity_at = updated_at WHERE last_activity_at IS NULL");
                }
            }
        }
        if ($pgsql) {
            $connection->statement(<<<SQL
                DO $$
                DECLARE c_name text;
                BEGIN
                    SELECT conname INTO c_name
                    FROM pg_constraint
                    WHERE conrelid = '{$sessionsTable}'::regclass
                      AND contype = 'c'
                      AND pg_get_constraintdef(oid) LIKE '%archived%'
                      AND pg_get_constraintdef(oid) NOT LIKE '%deleted%'
                    LIMIT 1;
                    IF c_name IS NOT NULL THEN
                        EXECUTE format('ALTER TABLE {$sessions} DROP CONSTRAINT %I', c_name);
                        ALTER TABLE {$sessions} ADD CONSTRAINT {$this->idx('ai_chat_sessions_state_chk')}
                            CHECK (state IN ('active', 'archived', 'deleted'));
                    END IF;
                END $$;
                SQL);
        }
        $this->ensureChatResourceIndex();
        $connection->statement("CREATE UNIQUE INDEX IF NOT EXISTS {$this->idx('ai_chat_sessions_client_req')} ON {$sessions} (tenant_id, project_scope, owner_subject, client_request_id) WHERE client_request_id IS NOT NULL");

        $messageColumns = [
            'proposal_json' => $jsonType.' NULL',
            'applied_revision_id' => ($pgsql ? 'varchar(128)' : 'text').' NULL',
            'applied_block_id' => ($pgsql ? 'varchar(128)' : 'text').' NULL',
            'applied_command_id' => ($pgsql ? 'varchar(128)' : 'text').' NULL',
            'usage_json' => $jsonType.' NULL',
            'provider' => ($pgsql ? 'varchar(64)' : 'text').' NULL',
            'model' => ($pgsql ? 'varchar(128)' : 'text').' NULL',
        ];
        if ($schema->hasTable($messagesTable)) {
            foreach ($messageColumns as $col => $def) {
                if (! $schema->hasColumn($messagesTable, $col)) {
                    $connection->statement("ALTER TABLE {$messages} ADD COLUMN {$col} {$def}");
                }
            }
        }

        if (! $schema->hasTable($rulesTable)) {
            $connection->statement(<<<SQL
                CREATE TABLE {$rules} (
                    rule_id {$uuid} PRIMARY KEY NOT NULL,
                    session_id {$uuid} NOT NULL REFERENCES {$sessions}(session_id) ON DELETE CASCADE,
                    tenant_id {$opaque} NOT NULL CHECK ({$opaqueLength('tenant_id')}),
                    project_scope {$opaque} NOT NULL CHECK ({$opaqueLength('project_scope')}),
                    owner_subject {$opaque} NOT NULL CHECK ({$opaqueLength('owner_subject')}),
                    pinned {$boolType} NOT NULL DEFAULT {$boolTrue},
                    key_id varchar(128) NOT NULL CHECK (length(key_id) BETWEEN 1 AND 128),
                    encrypted_body {$binary} NOT NULL CHECK ({$bytes}(encrypted_body) > 0),
                    created_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                SQL);
            $connection->statement("CREATE INDEX IF NOT EXISTS {$this->idx('ai_chat_rules_session')} ON {$rules} (session_id, created_at, rule_id)");
        }

        if (! $schema->hasTable($summariesTable)) {
            $connection->statement(<<<SQL
                CREATE TABLE {$summaries} (
                    session_id {$uuid} PRIMARY KEY NOT NULL REFERENCES {$sessions}(session_id) ON DELETE CASCADE,
                    tenant_id {$opaque} NOT NULL CHECK ({$opaqueLength('tenant_id')}),
                    project_scope {$opaque} NOT NULL CHECK ({$opaqueLength('project_scope')}),
                    owner_subject {$opaque} NOT NULL CHECK ({$opaqueLength('owner_subject')}),
                    covered_message_count integer NOT NULL DEFAULT 0 CHECK (covered_message_count >= 0),
                    key_id varchar(128) NOT NULL CHECK (length(key_id) BETWEEN 1 AND 128),
                    encrypted_summary {$binary} NOT NULL CHECK ({$bytes}(encrypted_summary) > 0),
                    updated_at {$stamp} NOT NULL DEFAULT CURRENT_TIMESTAMP
                )
                SQL);
        }
    }
}
