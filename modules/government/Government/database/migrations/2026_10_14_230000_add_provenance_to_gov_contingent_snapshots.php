<?php

declare(strict_types=1);

use Government\Domain\Models\GovSchoolContingentSnapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** C2.2: school provenance of each snapshot; legacy rows keep a null completeness (unknown → treated as incomplete). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new GovSchoolContingentSnapshot)->getTable(), function (Blueprint $table): void {
            $table->string('completeness', 16)->nullable();
            $table->jsonb('source_provenance')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table((new GovSchoolContingentSnapshot)->getTable(), fn (Blueprint $table) => $table->dropColumn(['completeness', 'source_provenance']));
    }
};
