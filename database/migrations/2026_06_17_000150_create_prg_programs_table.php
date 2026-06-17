<?php

declare(strict_types=1);

use App\Models\Education\Methodology;
use App\Models\Organization\Region;
use App\Models\Program\Program;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('region_id')
                ->index()
                ->constrained(table: (new Region)->getTable())
                ->cascadeOnDelete();
            $table->string('name');
            $table->smallInteger('academic_year');
            $table->smallInteger('grade_from');
            $table->smallInteger('grade_to');
            $table->foreignUuid('default_methodology_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Methodology)->getTable())
                ->nullOnDelete();
            $table->boolean('ministry_approved')->default(false);
            $table->timestamp('approved_at')->nullable();
            // Наследование от родительской программы (самоссылка). FK — отдельным ALTER ниже
            // по той же причине, что и в edu_disciplines (Postgres: FK раньше PRIMARY KEY).
            $table->uuid('parent_program_id')->nullable()->index();
            $table->boolean('inherit_disciplines')->default(true);
            $table->boolean('inherit_materials')->default(true);
            $table->boolean('inherit_methodology')->default(true);
            $table->string('override_mode', 20)->default('extend');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreign('parent_program_id')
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
        return (new Program)->getTable();
    }
};
