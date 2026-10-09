<?php

declare(strict_types=1);

use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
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
        DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');

        Schema::create((new SchoolMinistryHistory)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->index()->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('ministry_id')->index()->constrained(table: (new Ministry)->getTable())->restrictOnDelete();
            $table->date('valid_from');
            $table->date('valid_to')->nullable();
            $table->string('reason', 100)->nullable();
            $table->foreignUuid('created_by')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['school_id', 'valid_from']);
        });

        $table = (new SchoolMinistryHistory)->getTable();
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT org_school_ministry_history_range CHECK (valid_to IS NULL OR valid_to > valid_from)");
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT org_school_ministry_history_no_overlap EXCLUDE USING gist (school_id WITH =, daterange(valid_from, valid_to, '[)') WITH &&)");
        DB::statement("CREATE UNIQUE INDEX org_school_ministry_history_open_uniq ON {$table} (school_id) WHERE valid_to IS NULL");
    }

    public function down(): void
    {
        Schema::dropIfExists((new SchoolMinistryHistory)->getTable());
    }
};
