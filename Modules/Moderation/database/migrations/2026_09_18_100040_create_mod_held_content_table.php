<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Moderation\Domain\Enums\HeldContentStatus;
use Moderation\Domain\Models\HeldContent;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->string('surface', 40);
            $table->string('content_ref', 40);
            $table->text('body');
            $table->text('original_body');
            $table->string('request_id', 40);
            $table->string('case_id', 40)->nullable();
            $table->string('status', 10)->default(HeldContentStatus::Held->value);
            $table->boolean('minor_surface')->default(true);
            $table->foreignUuid('resolved_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'school_id']);
        });

        $statuses = implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", HeldContentStatus::cases()));
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_held_content_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new HeldContent)->getTable();
    }
};
