<?php

declare(strict_types=1);

use App\Models\Education\Discipline;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 80)->unique();
            $table->string('name');
            // Самоссылка (алгебра ⊂ математика). FK вешаем отдельным ALTER ниже: в Postgres
            // Laravel добавляет FK раньше PRIMARY KEY, и самоссылка на ещё не созданный PK падает.
            $table->uuid('parent_id')->nullable()->index();
            $table->smallInteger('grade_from')->nullable();
            $table->smallInteger('grade_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
        });

        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreign('parent_id')
                ->references('id')
                ->on($this->table())
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Discipline)->getTable();
    }
};
