<?php

declare(strict_types=1);

use App\Models\Library\DigitalTextbook;
use App\Models\Library\DigitizationJob;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('digital_textbook_id')
                ->index()
                ->constrained(table: (new DigitalTextbook)->getTable())
                ->cascadeOnDelete();
            $table->string('job_type', 30);
            $table->string('status', 20)->default('queued');
            $table->string('queue_name', 50)->nullable();
            $table->smallInteger('attempts')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new DigitizationJob)->getTable();
    }
};
