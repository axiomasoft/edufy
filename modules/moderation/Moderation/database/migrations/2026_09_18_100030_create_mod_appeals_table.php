<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Moderation\Domain\Enums\AppealStatus;
use Moderation\Domain\Models\Appeal;
use Moderation\Domain\Models\Sanction;

return new class extends Migration
{
    public function up(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('sanction_id')->unique()->constrained(table: (new Sanction)->getTable())->restrictOnDelete();
            $table->foreignUuid('submitted_by')->constrained(table: 'users')->restrictOnDelete();
            $table->string('status', 15);
            $table->foreignUuid('reviewed_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->text('resolution_notes')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
        });

        // FSM-21 §3.3 anchor: terminal appeal state is overturned (not dismissed).
        $statuses = $this->enumValues(AppealStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_appeals_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Appeal)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
