<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiCrisisEvent;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            // Origin/correlation references, not a school partition of the existing personal crisis record.
            $table->uuid('notification_school_id')->nullable();
            $table->uuid('notification_source_event_id')->nullable()->unique();
            $table->uuid('notification_receipt_event_id')->nullable()->unique();
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_crisis_notification_source_pair CHECK (
            (notification_school_id IS NULL AND notification_source_event_id IS NULL)
            OR (notification_school_id IS NOT NULL AND notification_source_event_id IS NOT NULL))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_crisis_receipt_requires_source_time CHECK (
            notification_receipt_event_id IS NULL OR (notification_source_event_id IS NOT NULL AND parent_notified_at IS NOT NULL))");

        DB::table($this->table())->whereNull('notification_source_event_id')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                // Only the owning producer's exact, unambiguous, explicitly scoped outbox fact can bind legacy rows.
                $signals = DB::table('carrier_outbox')->where('name', 'aicore.crisis.detected')->where('owner_module', 'aicore')
                    ->where('schema_version', 1)->where('origin_scope_type', 'school')->whereNotNull('origin_scope_id')
                    ->whereJsonContains('payload', ['crisis_event_id' => $row->id, 'student_id' => $row->student_id])->limit(2)->get();
                if ($signals->count() === 1 && Str::isUuid($signals[0]->origin_scope_id)) {
                    DB::table($this->table())->where('id', $row->id)->whereNull('notification_source_event_id')->update([
                        'notification_school_id' => $signals[0]->origin_scope_id, 'notification_source_event_id' => $signals[0]->id,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        DB::transaction(function (): void {
            // ADD CHECK fences concurrent source/receipt writers as well as validating existing references.
            DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_crisis_notification_rollback_safe CHECK (
                notification_school_id IS NULL AND notification_source_event_id IS NULL AND notification_receipt_event_id IS NULL)");
            DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_crisis_notification_rollback_safe");
            DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_crisis_receipt_requires_source_time");
            DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_crisis_notification_source_pair");
            Schema::table($this->table(), function (Blueprint $table): void {
                $table->dropUnique(['notification_source_event_id']);
                $table->dropUnique(['notification_receipt_event_id']);
                $table->dropColumn(['notification_school_id', 'notification_source_event_id', 'notification_receipt_event_id']);
            });
        });
    }

    private function table(): string
    {
        return (new AiCrisisEvent)->getTable();
    }
};
