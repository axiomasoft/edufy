<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Moderation\Domain\Models\Report;
use Moderation\Infrastructure\Composition\OwnerAdmission;

/**
 * C5.1: named, idempotent report commands (reports.submit, held_message_reports.open). A repeated cascade of the same
 * caller fact finds its report by source_key instead of opening a duplicate.
 */
return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->string('source_key', 160)->nullable()->unique('mod_reports_source_key_unique');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropUnique('mod_reports_source_key_unique');
            $table->dropColumn('source_key');
        });
    }

    private function table(): string
    {
        return (new Report)->getTable();
    }
};
