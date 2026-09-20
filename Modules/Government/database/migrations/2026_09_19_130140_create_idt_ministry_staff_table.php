<?php

declare(strict_types=1);

use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new MinistryStaff)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->index()->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->foreignUuid('ministry_id')->index()->constrained(table: (new Ministry)->getTable())->restrictOnDelete();
            $table->string('position', 100)->nullable();
            $table->date('appointed_at')->nullable();
            $table->date('revoked_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['user_id', 'ministry_id']);
        });

        $table = (new MinistryStaff)->getTable();
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT idt_ministry_staff_active_revoked_sync CHECK (is_active = (revoked_at IS NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists((new MinistryStaff)->getTable());
    }
};
