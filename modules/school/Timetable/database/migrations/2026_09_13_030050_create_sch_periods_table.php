<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\Period;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('bell_schedule_id')->index()->constrained(table: (new BellSchedule)->getTable())->restrictOnDelete();
            $table->smallInteger('number');
            $table->string('name', 50)->nullable();
            $table->time('starts_at');
            $table->time('ends_at');
            $table->timestampsTz();
            $table->unique(['bell_schedule_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Period)->getTable();
    }
};
