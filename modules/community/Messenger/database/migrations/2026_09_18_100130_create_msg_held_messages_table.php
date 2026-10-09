<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\HeldMessage;
use Moderation\Domain\Models\Report;

return new class extends Migration
{
    public function up(): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('chatom_channel_ref', 40);
            $table->foreignUuid('sender_id')->constrained(table: 'users')->restrictOnDelete();
            $table->text('body')->nullable();
            $table->jsonb('attachments')->nullable();
            $table->string('client_message_id', 100)->nullable();
            $table->string('status', 10)->default(HeldMessageStatus::Held->value);
            $table->string('verdict', 15);
            $table->foreignUuid('ai_task_id')->nullable()->constrained(table: 'ai_tasks')->restrictOnDelete();
            $table->foreignUuid('report_id')->constrained(table: (new Report)->getTable())->restrictOnDelete();
            $table->string('released_message_ref', 40)->nullable();
            $table->timestampsTz();
            $table->index(['chatom_channel_ref', 'status']);
            $table->index(['sender_id']);
        });

        $statuses = $this->enumValues(HeldMessageStatus::cases());
        $verdicts = $this->enumValues(HeldMessageVerdict::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT msg_held_messages_status_domain CHECK (status IN ({$statuses}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT msg_held_messages_verdict_domain CHECK (verdict IN ({$verdicts}))");
    }

    public function down(): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new HeldMessage)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
