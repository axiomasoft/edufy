<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiPrimaryCollection;
use Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        $table = (new AiPrimaryCollection)->getTable();

        Schema::create($table, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('student_id')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->string('kind', 20);
            $table->text('body');
            $table->string('adapter_name', 100);
            $table->timestampTz('stored_at');
            $table->timestamps();
        });

        DB::statement(
            "ALTER TABLE {$table} ADD CONSTRAINT ai_primary_collections_kind_check CHECK (kind IN ('voice', 'transcript'))",
        );
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists((new AiPrimaryCollection)->getTable());
    }
};
