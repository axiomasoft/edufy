<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\Building;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('building_id')->nullable()->index()->constrained(table: (new Building)->getTable())->nullOnDelete();
            $table->string('name', 100);
            $table->string('room_type', 30);
            $table->smallInteger('capacity')->nullable();
            $table->smallInteger('floor')->nullable();
            $table->jsonb('equipment')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['school_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Room)->getTable();
    }
};
