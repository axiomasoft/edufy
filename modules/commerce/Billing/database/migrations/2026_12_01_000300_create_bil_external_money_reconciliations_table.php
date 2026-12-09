<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::create('bil_monetary_qualification_heads', function (Blueprint $table): void {
            $table->text('account_id')->primary();
            $table->bigInteger('last_backfill_seq');
            $table->timestampTz('updated_at');
        });
        DB::statement('ALTER TABLE commerce.bil_monetary_qualification_heads ADD CHECK (last_backfill_seq >= 0)');

        Schema::create('bil_monetary_qualifications', function (Blueprint $table): void {
            $table->text('account_id');
            $table->bigInteger('backfill_seq');
            $table->text('reservation_id');
            $table->text('usage_event_id');
            $table->char('request_digest', 64);
            $table->jsonb('decision_payload');
            $table->primary(['account_id', 'backfill_seq']);
            $table->foreign('account_id')->references('account_id')->on('bil_monetary_qualification_heads');
        });
        Schema::create('bil_external_money_reconciliations', function (Blueprint $table): void {
            $table->text('account_id');
            $table->text('reservation_id');
            $table->text('operation_id');
            $table->char('input_digest', 64);
            $table->text('evidence_ref');
            $table->jsonb('receipt_payload');
            $table->primary(['account_id', 'reservation_id', 'operation_id']);
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists('bil_external_money_reconciliations');
        Schema::dropIfExists('bil_monetary_qualifications');
        Schema::dropIfExists('bil_monetary_qualification_heads');
    }
};
