<?php

declare(strict_types=1);

use App\Models\Course\Course;
use App\Models\Education\Discipline;
use App\Models\Education\Methodology;
use App\Models\User\User;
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
                ->constrained(table: (new Discipline)->getTable())->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->jsonb('target_weak_topics')->nullable();
            $table->smallInteger('grade_from')->nullable();
            $table->smallInteger('grade_to')->nullable();
            $table->smallInteger('estimated_lessons')->nullable();
            $table->foreignUuid('methodology_id')
                ->nullable()->index()
                ->constrained(table: (new Methodology)->getTable())->nullOnDelete();
            $table->string('scope', 20);
            $table->boolean('is_published')->default(false);
            $table->foreignUuid('created_by')
                ->nullable()->index()
                ->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Course)->getTable();
    }
};
