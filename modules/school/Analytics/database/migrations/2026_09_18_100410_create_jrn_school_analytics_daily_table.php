<?php

declare(strict_types=1);

use Analytics\Domain\Models\SchoolAnalyticsDaily;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->date('date');
            $table->decimal('attendance_rate', total: 5, places: 4)->nullable();
            $table->decimal('avg_mark', total: 5, places: 2)->nullable();
            $table->integer('at_risk_students_count')->default(0);
            $table->integer('open_moderation_reports_count')->default(0);
            $table->decimal('ai_credits_burn_rate_pct', total: 5, places: 2)->nullable();
            $table->integer('enrollment_requests_pending_count')->default(0);
            $table->timestampsTz();
            $table->unique(['school_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new SchoolAnalyticsDaily)->getTable();
    }
};
