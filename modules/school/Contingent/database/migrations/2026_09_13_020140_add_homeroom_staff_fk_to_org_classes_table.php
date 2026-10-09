<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A4.2 (A4.1-3): the foreign key from SchoolOrg's org_classes.homeroom_staff_id to Contingent's idt_school_staff is
 * installed by Contingent — the module that owns the referenced table and already depends on SchoolOrg. The column
 * itself belongs to SchoolOrg (2026_09_13_020139). Same service, same schema; migration name kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_classes', function (Blueprint $table): void {
            $table->foreign('homeroom_staff_id')->references('id')->on('idt_school_staff')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('org_classes', function (Blueprint $table): void {
            $table->dropForeign(['homeroom_staff_id']);
        });
    }
};
