<?php

declare(strict_types=1);

use App\Models\Education\Discipline;
use App\Models\Program\Program;
use App\Models\Program\ProgramDiscipline;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('program_id')
                ->index()
                ->constrained(table: (new Program)->getTable())
                ->cascadeOnDelete();
            $table->foreignUuid('discipline_id')
                ->index()
                ->constrained(table: (new Discipline)->getTable())
                ->cascadeOnDelete();
            $table->smallInteger('hours_per_week')->nullable();
            $table->boolean('is_mandatory')->default(true);
            $table->timestamp('created_at')->nullable();

            $table->unique(['program_id', 'discipline_id'], 'prg_disciplines_program_discipline_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ProgramDiscipline)->getTable();
    }
};
