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
        $db->connection()->getSchemaBuilder()->table($db->table('ai_proposals'), static function (Blueprint $table): void {
            $table->string('decision_command_id')->nullable();
        });
    }

    public function down(): void
    {
        $db = Container::getInstance()->make(OfficeDatabase::class);
        $schema = $db->connection()->getSchemaBuilder();
        $tableName = $db->table('ai_proposals');
        if ($schema->hasTable($tableName) && $schema->hasColumn($tableName, 'decision_command_id')) {
            $schema->table($tableName, static function (Blueprint $table): void {
                $table->dropColumn('decision_command_id');
            });
        }
    }
};
