<?php

declare(strict_types=1);

use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\Organization\Ministry;
use App\Models\Organization\Region;
use App\Models\Organization\School;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('discipline_id')
                ->index()
                ->constrained(table: (new Discipline)->getTable())
                ->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('title');
            $table->string('author')->nullable();
            $table->string('publisher')->nullable();
            $table->smallInteger('edition_year')->nullable();
            $table->smallInteger('grade')->nullable();
            $table->string('scope', 20);
            $table->foreignUuid('ministry_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Ministry)->getTable())
                ->nullOnDelete();
            $table->foreignUuid('region_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Region)->getTable())
                ->nullOnDelete();
            $table->foreignUuid('school_id')
                ->nullable()
                ->index()
                ->constrained(table: (new School)->getTable())
                ->nullOnDelete();
            $table->boolean('is_digitized')->default(false);
            // FK на lib_textbooks добавляется ALTER-миграцией: материалы и учебники ссылаются
            // друг на друга (textbook.material_id ↔ material.digital_textbook_id).
            $table->uuid('digital_textbook_id')->nullable()->index();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Material)->getTable();
    }
};
