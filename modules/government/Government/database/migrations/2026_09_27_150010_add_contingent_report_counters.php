<?php

declare(strict_types=1);

use Government\Domain\Models\GovSchoolContingentSnapshot;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new GovSchoolContingentSnapshot)->getTable(), function (Blueprint $table): void {
            $table->unsignedInteger('gia_participants_count')->nullable();
            $table->unsignedInteger('gia_passed_count')->nullable();
            $table->unsignedInteger('certificates_issued_count')->nullable();
            $table->unsignedInteger('certificates_with_honors_count')->nullable();
            $table->jsonb('staff_by_category')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table((new GovSchoolContingentSnapshot)->getTable(), fn (Blueprint $table) => $table->dropColumn(['gia_participants_count', 'gia_passed_count', 'certificates_issued_count', 'certificates_with_honors_count', 'staff_by_category']));
    }
};
