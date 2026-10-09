<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Moderation\Domain\Enums\SanctionKind;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\Sanction;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->foreignUuid('user_id')->constrained(table: 'users')->restrictOnDelete();
            $table->string('kind', 20);
            $table->string('scope_type', 60)->nullable();
            $table->uuid('scope_id')->nullable();
            $table->foreignUuid('issued_by')->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('report_id')->nullable()->constrained(table: (new Report)->getTable())->restrictOnDelete();
            $table->text('reason');
            $table->string('status', 10)->default(SanctionStatus::Active->value);
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index(['scope_type', 'scope_id']);
            $table->index(['user_id', 'ends_at']);
        });

        $kinds = $this->enumValues(SanctionKind::cases());
        $statuses = $this->enumValues(SanctionStatus::cases());

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_sanctions_kind_domain CHECK (kind IN ({$kinds}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_sanctions_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Sanction)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
