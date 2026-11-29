<?php

declare(strict_types=1);

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');

        DB::unprepared(<<<'SQL'
            CREATE TABLE ai_consent_worker_leases (
                lease_key        varchar(64) PRIMARY KEY,
                owner_token      uuid        NOT NULL,
                owner_label      varchar(120) NOT NULL DEFAULT 'worker',
                acquired_at      timestamptz NOT NULL DEFAULT clock_timestamp(),
                heartbeat_at     timestamptz NOT NULL DEFAULT clock_timestamp(),
                lease_expires_at timestamptz NOT NULL,
                CONSTRAINT ai_consent_worker_leases_expiry_chk
                    CHECK (lease_expires_at > heartbeat_at)
            );

            CREATE INDEX ai_consent_worker_leases_expires_idx
                ON ai_consent_worker_leases (lease_expires_at);
            SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');

        Schema::dropIfExists('ai_consent_worker_leases');
    }
};
