<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Messenger\Domain\Enums\MessagePermission;
use Messenger\Domain\Models\MessagePolicy;
use Messenger\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->nullable()->constrained(table: 'org_schools')->nullOnDelete();
            $table->string('actor_role', 20);
            $table->string('target_role', 20);
            $table->string('permission', 15);
            $table->smallInteger('min_target_age')->nullable();
            $table->foreignUuid('updated_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['school_id', 'actor_role', 'target_role']);
        });

        $permissions = $this->enumValues(MessagePermission::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT msg_policies_permission_domain CHECK (permission IN ({$permissions}))");
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new MessagePolicy)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
