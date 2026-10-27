<?php

declare(strict_types=1);

use Contingent\Domain\Models\StaffSanction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $name = (new StaffSanction)->getTable();
        Schema::create($name, function (Blueprint $table): void {
            // Owner sanction IDs and users are references only; no cross-service FK.
            $table->uuid('id')->primary();
            $table->uuid('user_id')->index();
            $table->uuid('school_id')->nullable()->index();
            $table->string('kind', 32);
            $table->string('sanction_status', 16);
            $table->bigInteger('sanction_revision');
            $table->boolean('restoration_pending');
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT idt_staff_sanctions_revision_check CHECK (sanction_revision >= 1)");
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT idt_staff_sanctions_kind_scope_check CHECK ((kind = 'platform_ban' AND school_id IS NULL) OR (kind = 'teaching_suspension' AND school_id IS NOT NULL))");
        DB::statement("ALTER TABLE {$name} ADD CONSTRAINT idt_staff_sanctions_status_check CHECK (sanction_status IN ('active', 'revoked', 'expired') AND (NOT restoration_pending OR sanction_status <> 'active'))");
    }

    public function down(): void
    {
        Schema::dropIfExists((new StaffSanction)->getTable());
    }
};
