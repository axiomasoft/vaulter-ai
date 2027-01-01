<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Vaulter\Ai\Core\Persistence\OfficeDatabase;
use Vaulter\Ai\Core\Schema\OfficeCoreSchema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return app(OfficeDatabase::class)->connection()->getNameWithReadWriteType();
    }

    public function up(): void
    {
        app(OfficeCoreSchema::class)->allowOpaqueChatResourceIds();
    }

    public function down(): void
    {
        // Narrowing to UUID would invalidate existing opaque resource bindings.
    }
};
