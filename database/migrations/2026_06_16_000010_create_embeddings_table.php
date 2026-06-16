<?php

declare(strict_types=1);

use App\Models\AI\Embedding;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuidMorphs('embeddable');
            $table->string('embedding_type', 20);
            $table->string('vector_id');
            $table->integer('dimensions');
            $table->string('embedding_version')->index();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Embedding)->getTable();
    }
};
