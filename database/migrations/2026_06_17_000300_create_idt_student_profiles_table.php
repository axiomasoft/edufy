<?php

declare(strict_types=1);

use App\Models\Education\Methodology;
use App\Models\Identity\StudentProfile;
use App\Models\Organization\Region;
use App\Models\Organization\School;
use App\Models\User\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            // PK = student_id (1:1 с users).
            $table->foreignUuid('student_id')
                ->primary()
                ->constrained(table: (new User)->getTable())
                ->cascadeOnDelete();
            $table->foreignUuid('school_id')
                ->nullable()->index()
                ->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->foreignUuid('region_id')
                ->nullable()->index()
                ->constrained(table: (new Region)->getTable())->nullOnDelete();
            $table->smallInteger('grade')->nullable();
            $table->jsonb('psychotype_tags')->nullable();
            $table->string('motivation_type', 50)->nullable();
            $table->smallInteger('optimal_session_min')->default(40);
            $table->jsonb('peak_hours')->nullable();
            $table->jsonb('subject_affinity')->nullable();
            $table->foreignUuid('active_methodology_id')
                ->nullable()->index()
                ->constrained(table: (new Methodology)->getTable())->nullOnDelete();
            $table->float('profile_confidence')->default(0);
            $table->integer('total_sessions')->default(0);
            $table->integer('total_study_minutes')->default(0);
            $table->integer('streak_days')->default(0);
            $table->timestamp('last_session_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new StudentProfile)->getTable();
    }
};
