<?php

declare(strict_types=1);

use App\Models\Tutoring\LearningGoal;
use App\Models\Tutoring\TutorStudent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Замыкает цикл tut_students ↔ tut_goals: goals создаются после students, поэтому
     * обратную ссылку primary_goal_id вешаем здесь.
     */
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreign('primary_goal_id')
                ->references('id')
                ->on((new LearningGoal)->getTable())
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropForeign(['primary_goal_id']);
        });
    }

    private function table(): string
    {
        return (new TutorStudent)->getTable();
    }
};
