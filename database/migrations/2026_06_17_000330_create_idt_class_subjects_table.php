<?php

declare(strict_types=1);

use App\Models\Education\Discipline;
use App\Models\Identity\ClassSubject;
use App\Models\Organization\SchoolClass;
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
            $table->foreignUuid('class_id')
                ->index()
                ->constrained(table: (new SchoolClass)->getTable())->cascadeOnDelete();
            $table->foreignUuid('discipline_id')
                ->index()
                ->constrained(table: (new Discipline)->getTable())->cascadeOnDelete();
            // teacher_id = NULL означает, что предмет ведёт только ИИ.
            $table->foreignUuid('teacher_id')
                ->nullable()->index()
                ->constrained(table: (new User)->getTable())->nullOnDelete();
            $table->boolean('ai_enabled')->default(true);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ClassSubject)->getTable();
    }
};
