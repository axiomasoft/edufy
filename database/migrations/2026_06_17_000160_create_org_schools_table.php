<?php

declare(strict_types=1);

use App\Models\Organization\Ministry;
use App\Models\Organization\Region;
use App\Models\Organization\School;
use App\Models\Program\Program;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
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
            $table->foreignUuid('program_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Program)->getTable())
                ->nullOnDelete();
            $table->string('name');
            $table->string('type', 50);
            $table->string('city', 100)->nullable();
            $table->text('address')->nullable();
            $table->string('inn', 12)->nullable()->unique();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone', 20)->nullable();
            $table->string('plan', 50)->default('pilot');
            $table->boolean('is_active')->default(true);
            $table->timestamp('onboarded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new School)->getTable();
    }
};
