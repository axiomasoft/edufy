<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;
use Showcase\Domain\Enums\EnrollmentRequestStatus;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Domain\Models\Site;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('site_id')->constrained(table: (new Site)->getTable())->restrictOnDelete();
            $table->foreignUuid('school_id')->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->string('parent_name');
            $table->string('phone', 20);
            $table->string('email')->nullable();
            $table->smallInteger('child_grade')->nullable();
            $table->text('comment')->nullable();
            $table->string('status', 15)->default(EnrollmentRequestStatus::New->value);
            $table->foreignUuid('processed_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('enrollment_id')->nullable()->constrained(table: (new SchoolEnrollment)->getTable())->restrictOnDelete();
            $table->foreignUuid('student_user_id')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['school_id', 'status']);
        });

        // FSM-01 §3 anchor: approved/cancelled are distinct enrollment-request terminals.
        $statuses = $this->enumValues(EnrollmentRequestStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT pub_enrollment_requests_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new EnrollmentRequest)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
