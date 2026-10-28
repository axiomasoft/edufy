<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('idt_staff_sanctions', function (Blueprint $table): void {
            $table->boolean('deleted')->default(false);
        });
        DB::statement('ALTER TABLE idt_staff_sanctions DROP CONSTRAINT idt_staff_sanctions_status_check');
        DB::statement("ALTER TABLE idt_staff_sanctions ADD CONSTRAINT idt_staff_sanctions_status_check CHECK (sanction_status IN ('active', 'revoked', 'expired') AND (NOT restoration_pending OR deleted OR sanction_status <> 'active'))");
        Schema::table('idt_sanction_projection_runs', function (Blueprint $table): void {
            $table->uuid('reconciliation_after_id')->nullable();
            $table->boolean('reconciliation_complete')->default(false);
        });
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE idt_staff_sanctions DROP CONSTRAINT idt_staff_sanctions_status_check');
        DB::statement("ALTER TABLE idt_staff_sanctions ADD CONSTRAINT idt_staff_sanctions_status_check CHECK (sanction_status IN ('active', 'revoked', 'expired') AND (NOT restoration_pending OR sanction_status <> 'active'))");
        Schema::table('idt_staff_sanctions', function (Blueprint $table): void {
            $table->dropColumn('deleted');
        });
        Schema::table('idt_sanction_projection_runs', function (Blueprint $table): void {
            $table->dropColumn(['reconciliation_after_id', 'reconciliation_complete']);
        });
    }
};
