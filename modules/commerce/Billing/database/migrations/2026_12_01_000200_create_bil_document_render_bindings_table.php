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

        Schema::create('bil_document_render_bindings', function (Blueprint $table): void {
            $table->string('seller_ref');
            $table->string('environment', 4);
            $table->string('upload_key', 128);
            $table->string('legal_document_ref');
            $table->string('document_number');
            $table->string('document_category', 24);
            $table->unsignedSmallInteger('reporting_year');
            $table->string('billing_account_ref');
            $table->date('reporting_period_end');
            $table->timestampTz('issued_at', 6);
            $table->string('scope_type', 16);
            $table->uuid('scope_id');
            $table->uuid('operation_id')->unique();
            $table->uuid('staged_upload_id')->nullable();
            $table->string('output_digest', 71);
            $table->string('blob_ref')->nullable();
            $table->timestampTz('extended_hold_until', 6)->nullable();
            $table->timestampTz('retention_until', 6)->nullable();
            $table->timestampTz('effective_hold_until', 6)->nullable();

            $table->primary(['seller_ref', 'environment', 'upload_key'], 'bil_render_bindings_pk');
            $table->index(['seller_ref', 'environment', 'blob_ref'], 'bil_render_bindings_blob_idx');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');

        Schema::dropIfExists('bil_document_render_bindings');
    }
};
