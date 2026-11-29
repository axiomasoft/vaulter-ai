<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return Container::getInstance()->make(OfficeDatabase::class)->connection()->getNameWithReadWriteType();
    }

    public function up(): void
    {
        $db = Container::getInstance()->make(OfficeDatabase::class);
        $schema = $db->connection()->getSchemaBuilder();
        $schema->create($db->table('ai_review_projections'), static function (Blueprint $table) use ($db): void {
            $table->uuid('id')->primary();
            $table->string('tenant_id');
            $table->string('project_scope');
            $table->string('resource_id');
            $table->uuid('proposal_id');
            $table->string('initiator_subject');
            $table->string('owner_key');
            $table->char('fingerprint', 64);
            $table->bigInteger('source_version');
            $table->bigInteger('delivered_version')->default(0);
            $table->string('phase', 16);
            $table->string('command_id')->nullable();
            $table->uuid('receipt_id')->nullable();
            $table->string('reason', 64)->nullable();
            $table->timestampTz('available_at')->nullable();
            $table->timestampTz('reconcile_at')->nullable();
            $table->integer('attempts')->default(0);
            $table->string('last_error')->nullable();
            $table->string('delivery_result', 32)->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
            $table->string('decided_by_subject')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('occurred_at');
            $table->unique(['tenant_id', 'project_scope', 'resource_id', 'proposal_id'], $db->table('aip_scope'));
            $table->index(['available_at', 'id'], $db->table('aip_ready'));
            $table->index(['reconcile_at', 'id'], $db->table('aip_reconcile'));
            $table->index('proposal_id', $db->table('aip_proposal'));
            $table->foreign('proposal_id', $db->table('aip_proposal_fk'))->references('proposal_id')->on($db->table('ai_proposals'))->cascadeOnDelete();
        });
        $schema->create($db->table('ai_review_backfills'), static function (Blueprint $table): void {
            $table->string('tenant_id')->primary();
            $table->uuid('legacy_cursor')->nullable();
            $table->uuid('proposal_cursor')->nullable();
        });
    }

    public function down(): void
    {
        $db = Container::getInstance()->make(OfficeDatabase::class);
        $schema = $db->connection()->getSchemaBuilder();
        $schema->dropIfExists($db->table('ai_review_backfills'));
        $schema->dropIfExists($db->table('ai_review_projections'));
    }
};
