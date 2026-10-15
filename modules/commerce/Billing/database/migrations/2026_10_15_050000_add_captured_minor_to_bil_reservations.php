<?php

declare(strict_types=1);

use Billing\Domain\Models\Reservation;
use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** C4.1: the captured amount of a reservation (≤ reserved); set only by the single winning capture. */
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->unsignedBigInteger('captured_minor')->nullable();
        });
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT bil_reservations_captured_within CHECK (captured_minor IS NULL OR (captured_minor > 0 AND captured_minor <= amount_minor AND state = 'captured'))");
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn('captured_minor');
        });
    }

    private function table(): string
    {
        return (new Reservation)->getTable();
    }
};
