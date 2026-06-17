<?php

declare(strict_types=1);

use App\Models\Identity\StudentEnrollment;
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
            $table->foreignUuid('student_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->foreignUuid('class_id')
                ->index()
                ->constrained(table: (new SchoolClass)->getTable())->cascadeOnDelete();
            $table->date('enrolled_at');
            $table->date('left_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();

            $table->unique(['student_id', 'class_id'], 'idt_enrollments_student_class_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new StudentEnrollment)->getTable();
    }
};
