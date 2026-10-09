<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Messenger\Domain\Enums\BridgeEventStatus;
use Messenger\Domain\Models\BridgeEvent;

return new class extends Migration
{
    public function up(): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->char('event_id', 26)->primary();
            $table->string('event', 60);
            $table->string('subject_public_id', 40);
            $table->timestampTz('occurred_at');
            $table->string('status', 10);
            $table->string('chatom_message_ref', 40)->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampTz('created_at');
            $table->index(['subject_public_id']);
            $table->index(['status']);
        });

        $statuses = $this->enumValues(BridgeEventStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT msg_bridge_events_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new BridgeEvent)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
