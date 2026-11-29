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
            CREATE TABLE ai_partition_maintenance_steps (
                id                bigserial    PRIMARY KEY,
                parent_table      varchar(63)  NOT NULL,
                partition_name    varchar(63)  NOT NULL,
                relation_oid      bigint       NOT NULL,
                lower_bound       timestamptz  NOT NULL,
                upper_bound       timestamptz  NOT NULL,
                status            varchar(20)  NOT NULL DEFAULT 'attached',
                last_action       varchar(32)  NULL,
                last_skip_reason  varchar(64)  NULL,
                last_error        text         NULL,
                detached_at       timestamptz  NULL,
                dropped_at        timestamptz  NULL,
                created_at        timestamptz  NOT NULL DEFAULT clock_timestamp(),
                updated_at        timestamptz  NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT ai_part_steps_parent_chk
                    CHECK (parent_table = 'ai_task_payloads'),
                CONSTRAINT ai_part_steps_status_chk
                    CHECK (status IN ('attached', 'detaching', 'detached', 'dropped')),
                CONSTRAINT ai_part_steps_bounds_chk
                    CHECK (lower_bound < upper_bound),
                CONSTRAINT ai_part_steps_identity_uniq
                    UNIQUE (parent_table, partition_name, relation_oid)
            );

            CREATE INDEX ai_part_steps_parent_status_idx
                ON ai_partition_maintenance_steps (parent_table, status, id);

            -- Runtime receives schema-wide CRUD grants. Only the table owner may supply recovery identities.
            ALTER TABLE ai_partition_maintenance_steps ENABLE ROW LEVEL SECURITY;
            SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');

        Schema::dropIfExists('ai_partition_maintenance_steps');
    }
};
