<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        $table = (new AiTaskPayload)->getTable();
        $tasks = (new AiTask)->getTable();

        DB::statement(<<<SQL
            CREATE TABLE {$table} (
                id uuid NOT NULL,
                ai_task_id uuid NOT NULL REFERENCES {$tasks}(id) ON DELETE CASCADE,
                input jsonb NOT NULL,
                output jsonb NULL,
                created_at timestamptz NOT NULL,
                PRIMARY KEY (id, created_at),
                UNIQUE (ai_task_id, created_at)
            ) PARTITION BY RANGE (created_at)
            SQL);

        $start = new DateTimeImmutable('monday this week midnight', new DateTimeZone('UTC'));
        $end = $start->modify('+1 week');
        $partition = sprintf('ai_task_payloads_y%s_w%02d', $start->format('o'), (int) $start->format('W'));

        DB::statement(sprintf(
            "CREATE TABLE %s PARTITION OF %s FOR VALUES FROM ('%s') TO ('%s')",
            $partition,
            $table,
            $start->format('Y-m-d H:i:sP'),
            $end->format('Y-m-d H:i:sP'),
        ));
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists((new AiTaskPayload)->getTable());
    }
};
