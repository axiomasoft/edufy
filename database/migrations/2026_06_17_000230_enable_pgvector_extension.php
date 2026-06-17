<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Включает расширение pgvector до создания таблиц с колонками vector. Отдельная миграция,
     * чтобы операция была идемпотентной и переиспользовалась будущими векторными таблицами.
     */
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
    }

    public function down(): void
    {
        // Расширение не удаляем: его могут использовать другие таблицы.
    }
};
