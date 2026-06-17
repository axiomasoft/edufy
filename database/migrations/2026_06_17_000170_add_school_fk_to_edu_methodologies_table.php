<?php

declare(strict_types=1);

use App\Models\Education\Methodology;
use App\Models\Organization\School;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Вешает FK methodologies.school_id → org_schools после создания schools (методики
     * создаются раньше, т.к. от них зависят программы, а от программ — школы).
     */
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreign('school_id')
                ->references('id')
                ->on((new School)->getTable())
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropForeign(['school_id']);
        });
    }

    private function table(): string
    {
        return (new Methodology)->getTable();
    }
};
