<?php

declare(strict_types=1);

use App\Models\Education\Material;
use App\Models\Library\DigitalTextbook;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('material_id')
                ->index()
                ->constrained(table: (new Material)->getTable())
                ->cascadeOnDelete();
            $table->string('processing_status', 20)->default('pending');
            $table->integer('total_pages')->nullable();
            $table->integer('processed_pages')->default(0);
            $table->string('processing_model', 100)->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('processing_completed_at')->nullable();
            $table->text('source_file_url')->nullable();
            $table->string('vectorization_status', 20)->default('pending');
            $table->timestamp('last_embedded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new DigitalTextbook)->getTable();
    }
};
