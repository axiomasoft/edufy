<?php

declare(strict_types=1);

use App\Models\Education\Material;
use App\Models\Program\ProgramDiscipline;
use App\Models\Program\ProgramMaterial;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('program_discipline_id')
                ->index()
                ->constrained(table: (new ProgramDiscipline)->getTable())
                ->cascadeOnDelete();
            $table->foreignUuid('material_id')
                ->index()
                ->constrained(table: (new Material)->getTable())
                ->cascadeOnDelete();
            $table->boolean('is_primary')->default(false);
            $table->string('override_scope', 20)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ProgramMaterial)->getTable();
    }
};
