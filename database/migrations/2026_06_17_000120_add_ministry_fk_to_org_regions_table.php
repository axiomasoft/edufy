<?php

declare(strict_types=1);

use App\Models\Organization\Ministry;
use App\Models\Organization\Region;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Замыкает цикл regions ↔ ministries: ministries создаются после regions, поэтому FK
     * на ministry_id вешаем здесь, когда обе таблицы уже существуют.
     */
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreign('ministry_id')
                ->references('id')
                ->on((new Ministry)->getTable())
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropForeign(['ministry_id']);
        });
    }

    private function table(): string
    {
        return (new Region)->getTable();
    }
};
