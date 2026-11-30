<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::create('bil_tariffler_pool_refs', static function (Blueprint $table): void {
            $table->string('business_ref', 191)->primary();
            $table->uuid('pool_uuid')->unique();
            $table->uuid('space_id');
            $table->string('owner_type', 32);
            $table->uuid('owner_id');
            $table->string('meter_id', 128);
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['space_id', 'pool_uuid'])->references(['space_id', 'id'])->on('trf_pools');
        });
        Schema::create('bil_tariffler_grant_receipts', static function (Blueprint $table): void {
            $table->string('grant_key', 191)->primary();
            $table->uuid('grant_uuid')->unique();
            $table->uuid('pool_uuid');
            $table->uuid('command_receipt_id');
            $table->timestampTz('effective_at', 6);
            $table->timestampTz('expires_at', 6)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('pool_uuid')->references('pool_uuid')->on('bil_tariffler_pool_refs');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::dropIfExists('bil_tariffler_grant_receipts');
        Schema::dropIfExists('bil_tariffler_pool_refs');
    }
};
