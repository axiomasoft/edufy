<?php

declare(strict_types=1);

use App\Models\Identity\SchoolStaff;
use App\Models\Organization\School;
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
            $table->foreignUuid('user_id')
                ->index()
                ->constrained(table: (new User)->getTable())->cascadeOnDelete();
            $table->foreignUuid('school_id')
                ->index()
                ->constrained(table: (new School)->getTable())->cascadeOnDelete();
            $table->string('position', 100)->nullable();
            $table->date('hired_at')->nullable();
            $table->date('fired_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['user_id', 'school_id'], 'idt_school_staff_user_school_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new SchoolStaff)->getTable();
    }
};
