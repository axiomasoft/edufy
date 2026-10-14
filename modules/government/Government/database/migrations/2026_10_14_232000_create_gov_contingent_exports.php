<?php

declare(strict_types=1);

use Government\Domain\Models\GovContingentExport;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * C2.2: a released contingent export. The bytes live in Files (file_id); this row is the Government object Files asks
 * about on every download (government.visibility.check re-runs jurisdiction and ministry permission at that moment).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create((new GovContingentExport)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id')->index();
            $table->uuid('ministry_id');
            $table->uuid('requested_by');
            $table->string('format', 8);
            $table->string('sha256', 64);
            $table->unsignedInteger('size_bytes');
            $table->uuid('file_id')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists((new GovContingentExport)->getTable());
    }
};
