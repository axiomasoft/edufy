<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\ClassGroupMember;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropUnique(['group_id', 'student_id']);
        });

        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        DB::statement("CREATE UNIQUE INDEX org_class_group_members_open_episode_unique ON {$this->table()} (group_id, student_id) WHERE left_at IS NULL");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT org_class_group_members_no_period_overlap EXCLUDE USING gist (group_id WITH =, student_id WITH =, daterange(joined_at, COALESCE(left_at, 'infinity'::date), '[)') WITH &&)");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT org_class_group_members_no_period_overlap");
        DB::statement('DROP INDEX org_class_group_members_open_episode_unique');

        Schema::table($this->table(), function (Blueprint $table): void {
            $table->unique(['group_id', 'student_id']);
        });
    }

    private function table(): string
    {
        return (new ClassGroupMember)->getTable();
    }
};
