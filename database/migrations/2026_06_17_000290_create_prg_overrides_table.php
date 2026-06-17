<?php

declare(strict_types=1);

use App\Models\Program\Program;
use App\Models\Program\ProgramOverride;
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
                ->constrained(table: (new Program)->getTable())
                ->cascadeOnDelete();
            $table->string('entity_type', 30);
            // entity_id и replacement_entity_id — полиморфные ссылки (различаются по entity_type
            // на disciplines/materials/methodologies), поэтому без жёсткого FK.
            $table->uuid('entity_id');
            $table->string('override_action', 20);
            $table->uuid('replacement_entity_id')->nullable();
            $table->text('comment')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['program_id', 'entity_type'], 'prg_overrides_program_entity_type_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ProgramOverride)->getTable();
    }
};
