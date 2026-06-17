<?php

declare(strict_types=1);

use App\Models\Education\Material;
use App\Models\Library\DigitalTextbook;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Замыкает цикл materials ↔ lib_textbooks: учебник создаётся после материала, поэтому
     * обратную ссылку material.digital_textbook_id вешаем здесь.
     */
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreign('digital_textbook_id')
                ->references('id')
                ->on((new DigitalTextbook)->getTable())
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropForeign(['digital_textbook_id']);
        });
    }

    private function table(): string
    {
        return (new Material)->getTable();
    }
};
