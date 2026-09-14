<?php

declare(strict_types=1);

use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary(); $table->foreignUuid('club_id')->index()->constrained(table: (new Club)->getTable())->restrictOnDelete();
            $table->foreignUuid('student_id')->index()->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->string('status', 15)->default('pending'); $table->timestampTz('joined_at')->nullable(); $table->timestampTz('left_at')->nullable();
            $table->foreignUuid('created_by')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->foreignUuid('parent_approved_by')->nullable()->constrained(table: (new User)->getTable())->nullOnDelete(); $table->timestampTz('parent_approved_at')->nullable();
            $table->string('reason', 200)->nullable(); $table->timestampsTz(); $table->index(['club_id', 'status']); $table->index(['student_id', 'status']);
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_members_status_domain CHECK (status IN ('pending','active','left','rejected','removed'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_club_members_parent_approval_sync CHECK ((parent_approved_by IS NULL) = (parent_approved_at IS NULL))");
        DB::statement("CREATE UNIQUE INDEX org_club_members_open_uniq ON {$this->table()} (club_id, student_id) WHERE status IN ('pending','active')");
    }
    public function down(): void { Schema::dropIfExists($this->table()); }
    private function table(): string { return (new ClubMember)->getTable(); }
};
