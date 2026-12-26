<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::create('commerce.mkt_crm_enrollment_orders', function (Blueprint $table): void {
            $table->uuid('enrollment_request_id')->primary();
            $table->uuid('scope_id');
            $table->uuid('order_operation_id')->unique();
            $table->uuid('invoice_operation_id')->unique();
            $table->uuid('order_id')->nullable();
            $table->string('paid_service_ref', 191)->nullable();
            $table->string('invoice_ref', 191)->nullable();
            $table->timestampTz('enrolled_at');
            $table->jsonb('invoice_input')->nullable();
            $table->string('status', 32);
            $table->index('status');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        $run = getenv('TEST_RUN_ID');
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($run)
            || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run) !== 1) {
            throw new LogicException('Marketplace teardown requires a run-owned disposable clean-install database.');
        }

        $db = DB::connection($this->getConnection());
        $identity = $db->selectOne("SELECT current_database() AS database_name, shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()");
        if ($identity?->database_name !== 'edufy_clean_'.$run || $identity->marker !== 'edufy-test-run:'.$run) {
            throw new LogicException('Marketplace teardown requires a run-owned disposable clean-install database.');
        }

        $db->getSchemaBuilder()->drop('commerce.mkt_crm_enrollment_orders');
    }
};
