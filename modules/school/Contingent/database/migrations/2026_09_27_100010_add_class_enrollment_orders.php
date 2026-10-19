<?php

declare(strict_types=1);

use Contingent\Domain\Models\EnrollmentOrder;
use Contingent\Domain\Models\StudentEnrollment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new StudentEnrollment)->getTable(), function (Blueprint $table): void {
            // Existing episodes keep unknown historical provenance; all new owning writes require IDs.
            $table->foreignUuid('entry_order_id')->nullable()->constrained(table: (new EnrollmentOrder)->getTable())->restrictOnDelete();
            $table->foreignUuid('exit_order_id')->nullable()->constrained(table: (new EnrollmentOrder)->getTable())->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table((new StudentEnrollment)->getTable(), function (Blueprint $table): void {
            $table->dropConstrainedForeignId('entry_order_id');
            $table->dropConstrainedForeignId('exit_order_id');
        });
    }
};
