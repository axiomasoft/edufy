<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Notifications\Infrastructure\Composition\NotificationsAdmission as OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('notifications.migrations.execute');

        Schema::create('ntf_realtime_delivery_intents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('source_event_id', 64);
            $table->uuid('recipient_id');
            $table->string('tenant_key', 128);
            $table->string('category', 64);
            $table->jsonb('payload');
            $table->string('status', 24)->default('pending');
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_until')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at');
            $table->unique(['source_event_id', 'recipient_id']);
            $table->index(['status', 'next_attempt_at']);
            $table->index(['status', 'lease_until']);
        });

        DB::statement("ALTER TABLE ntf_realtime_delivery_intents ADD CHECK (status IN ('pending', 'leased', 'delivered'))");
    }

    public function down(): void
    {
        OwnerAdmission::require('notifications.migrations.execute');

        $runId = getenv('TEST_RUN_ID');
        $error = 'Realtime intent teardown requires the current run-owned disposable clean-install database.';
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($runId)
            || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $runId) !== 1) {
            throw new LogicException($error);
        }

        $identity = DB::selectOne(<<<'SQL'
            SELECT current_database() AS database_name, shobj_description(oid, 'pg_database') AS marker
            FROM pg_database WHERE datname = current_database()
            SQL);
        if ($identity?->database_name !== 'edufy_clean_'.$runId || $identity->marker !== 'edufy-test-run:'.$runId) {
            throw new LogicException($error);
        }

        Schema::drop('ntf_realtime_delivery_intents');
    }
};
