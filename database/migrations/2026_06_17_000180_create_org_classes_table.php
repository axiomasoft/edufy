<?php

declare(strict_types=1);

use App\Models\Organization\School;
use App\Models\Organization\SchoolClass;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')
                ->index()
                ->constrained(table: (new School)->getTable())
                ->cascadeOnDelete();
            $table->string('name', 50);
            $table->smallInteger('grade')->nullable();
            $table->smallInteger('year');
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new SchoolClass)->getTable();
    }
};
