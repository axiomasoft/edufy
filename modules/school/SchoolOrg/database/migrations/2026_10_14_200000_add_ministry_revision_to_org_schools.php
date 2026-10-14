<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** C2.1 (INV-83): revision of the eventual ministry projection (Government gov.school.jurisdiction_changed). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('org_schools', function (Blueprint $table): void {
            $table->unsignedInteger('ministry_revision')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('org_schools', function (Blueprint $table): void {
            $table->dropColumn('ministry_revision');
        });
    }
};
