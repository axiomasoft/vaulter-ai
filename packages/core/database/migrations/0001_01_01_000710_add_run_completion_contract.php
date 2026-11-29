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
        $tableName = $db->table('ai_runs');
        if (! $schema->hasTable($tableName)) {
            return;
        }
        $schema->table($tableName, static function (Blueprint $table) use ($schema, $tableName): void {
            if (! $schema->hasColumn($tableName, 'completion_contract')) {
                $table->string('completion_contract', 64)->default('legacy');
            }
            if (! $schema->hasColumn($tableName, 'completion_target_count')) {
                $table->integer('completion_target_count')->nullable();
            }
            if (! $schema->hasColumn($tableName, 'completion_target_hash')) {
                $table->string('completion_target_hash', 64)->nullable();
            }
        });
    }

    public function down(): void
    {
        $db = Container::getInstance()->make(OfficeDatabase::class);
        $schema = $db->connection()->getSchemaBuilder();
        $tableName = $db->table('ai_runs');
        if (! $schema->hasTable($tableName)) {
            return;
        }
        foreach (['completion_target_hash', 'completion_target_count', 'completion_contract'] as $column) {
            if ($schema->hasColumn($tableName, $column)) {
                $schema->table($tableName, static function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
