<?php

declare(strict_types=1);

use App\Models\AI\Session;
use App\Models\Lesson\Lesson;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Замыкает цикл lessons ↔ ai_sessions: ai_sessions создаётся после lessons, поэтому
     * обратную ссылку lessons.ai_session_id вешаем здесь.
     */
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreign('ai_session_id')
                ->references('id')
                ->on((new Session)->getTable())
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropForeign(['ai_session_id']);
        });
    }

    private function table(): string
    {
        return (new Lesson)->getTable();
    }
};
