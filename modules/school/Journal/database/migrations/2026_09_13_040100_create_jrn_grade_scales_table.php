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
        Schema::create('jrn_grade_scales', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->nullable()->index()->constrained(table: 'org_schools')->restrictOnDelete();
            $table->string('name', 100);
            $table->string('scale_type', 20);
            $table->jsonb('config');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE jrn_grade_scales ADD CONSTRAINT jrn_grade_scales_type_domain CHECK (scale_type IN ('numeric_5', 'numeric_10', 'numeric_100', 'percent', 'letter', 'pass_fail', 'custom'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('jrn_grade_scales');
    }
};
