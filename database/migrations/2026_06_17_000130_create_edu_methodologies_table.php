<?php

declare(strict_types=1);

use App\Models\Education\Methodology;
use App\Models\Organization\Ministry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 80)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('author')->nullable();
            $table->string('scope', 30);
            $table->foreignUuid('ministry_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Ministry)->getTable())
                ->nullOnDelete();
            // FK на org_schools добавляется ALTER-миграцией: schools создаются позже методик
            // (зависят от программ, которые зависят от методик).
            $table->uuid('school_id')->nullable()->index();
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
        return (new Methodology)->getTable();
    }
};
