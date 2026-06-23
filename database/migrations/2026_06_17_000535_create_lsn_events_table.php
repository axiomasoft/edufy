<?php

declare(strict_types=1);

use App\Models\Lesson\LessonEvent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Высокочастотная append-only телеметрия урока (внимание, поза, события подсказок/ответов).
 *
 * Раньше планировалась в ClickHouse — отложено (см. ADR-001): на текущих объёмах
 * партиционированная/плоская PG-таблица справляется, а ClickHouse-клиент в PHP — тонкое место.
 *
 * Таблица сознательно FK-light: lesson_id/ai_session_id/student_id — индексированные uuid
 * БЕЗ constrained(), чтобы firehose-вставки не платили за FK-проверки и таблицу можно было
 * позже без боли нарезать на PARTITION BY RANGE (ts). Ретеншн и erasure чистят по ts/student_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();

            // Связи без FK-констрейнтов — намеренно (throughput + partition-ready), см. докблок.
            $table->uuid('lesson_id');
            $table->uuid('ai_session_id')->nullable();
            $table->uuid('student_id');

            $table->timestampTz('ts', precision: 3)->useCurrent();
            $table->string('event_type', 30);
            $table->string('trigger_type', 20)->nullable();

            // Метрики внимания/позы — заполняются только для attention_update.
            $table->float('attention_score')->nullable();
            $table->boolean('gaze_on_screen')->nullable();
            $table->boolean('is_writing')->nullable();
            $table->unsignedSmallInteger('writing_pause_sec')->nullable();
            $table->string('pose', 20)->nullable();

            // Полезная нагрузка под конкретный тип события (id подсказки, id задачи и т.п.).
            $table->jsonb('payload')->nullable();

            // Аналитические срезы: по ученику, по сессии, по уроку — каждый во времени.
            $table->index(['student_id', 'ts']);
            $table->index(['ai_session_id', 'ts']);
            $table->index(['lesson_id', 'ts']);
        });

        // BRIN по ts — копеечный индекс для диапазонных сканов и обрезки по ретеншну
        // на append-only таблице с естественным временным порядком.
        DB::statement("CREATE INDEX lsn_events_ts_brin ON {$this->table()} USING brin (ts)");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new LessonEvent)->getTable();
    }
};
