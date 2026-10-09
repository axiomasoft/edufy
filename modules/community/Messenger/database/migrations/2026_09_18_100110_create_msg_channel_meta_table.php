<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Messenger\Contracts\ChannelKind;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('chatom_channel_ref', 40)->unique();
            $table->foreignUuid('school_id')->nullable()->constrained(table: 'org_schools')->nullOnDelete();
            $table->string('kind', 15);
            $table->foreignUuid('class_id')->nullable()->constrained(table: 'org_classes')->restrictOnDelete();
            $table->foreignUuid('class_subject_id')->nullable()->constrained(table: 'idt_class_subjects')->restrictOnDelete();
            $table->foreignUuid('club_id')->nullable()->constrained(table: 'org_clubs')->restrictOnDelete();
            $table->foreignUuid('provisioned_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['school_id', 'kind']);
            $table->index(['class_id']);
        });

        $kinds = $this->enumValues(ChannelKind::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT msg_channel_meta_kind_domain CHECK (kind IN ({$kinds}))");
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ChannelMeta)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
