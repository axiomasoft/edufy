<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A4.2 (A4.1-3): SchoolOrg's own column; the foreign key to Contingent's idt_school_staff is added by Contingent
 * (2026_09_13_020140), so SchoolOrg migrates without any other module of the service.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_classes', function (Blueprint $table): void {
            $table->uuid('homeroom_staff_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('org_classes', function (Blueprint $table): void {
            $table->dropColumn('homeroom_staff_id');
        });
    }
};
