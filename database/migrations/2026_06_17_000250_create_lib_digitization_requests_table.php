<?php

declare(strict_types=1);

use App\Models\Education\Discipline;
use App\Models\Education\Material;
use App\Models\Library\DigitizationRequest;
use App\Models\Organization\Region;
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
            $table->foreignUuid('requested_by')
                ->index()
                ->constrained(table: (new User)->getTable())
                ->cascadeOnDelete();
            $table->foreignUuid('discipline_id')
                ->index()
                ->constrained(table: (new Discipline)->getTable())
                ->cascadeOnDelete();
            $table->string('title');
            $table->string('author')->nullable();
            $table->string('publisher')->nullable();
            $table->smallInteger('edition_year')->nullable();
            $table->foreignUuid('region_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Region)->getTable())
                ->nullOnDelete();
            $table->text('uploaded_file_url')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('review_comment')->nullable();
            $table->foreignUuid('processed_material_id')
                ->nullable()
                ->index()
                ->constrained(table: (new Material)->getTable())
                ->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new DigitizationRequest)->getTable();
    }
};
