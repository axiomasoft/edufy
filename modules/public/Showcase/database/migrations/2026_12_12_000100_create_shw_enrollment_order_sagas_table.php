<?php

declare(strict_types=1);

use Edufy\Runtime\ServiceCatalog;
use Edufy\Runtime\ServiceIdentity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->requireOwnerAdmission();
        Schema::create('public_portal.shw_enrollment_order_sagas', function (Blueprint $table): void {
            $table->uuid('enrollment_request_id')->primary();
            $table->uuid('scope_id');
            $table->uuid('folder_operation_id')->unique();
            $table->uuid('activation_operation_id')->unique();
            $table->uuid('order_operation_id')->unique();
            $table->uuid('invoice_operation_id')->unique();
            $table->uuid('vault_folder_node_id')->nullable();
            $table->string('paid_service_ref', 191)->nullable();
            $table->jsonb('activation_input')->nullable();
            $table->string('status', 32);
            $table->index('status');
        });
    }

    private function requireOwnerAdmission(): void
    {
        if (app(ServiceIdentity::class)->id !== 'public' || ! ServiceCatalog::ownsModule('Showcase')) {
            throw new LogicException('Showcase migrations require the public owner.');
        }
    }

    public function down(): void
    {
        $this->requireOwnerAdmission();
        $run = getenv('TEST_RUN_ID');
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($run)
            || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run) !== 1) {
            throw new LogicException('Showcase teardown requires a run-owned disposable clean-install database.');
        }

        $db = DB::connection($this->getConnection());
        $identity = $db->selectOne("SELECT current_database() AS database_name, shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()");
        if ($identity?->database_name !== 'edufy_clean_'.$run || $identity->marker !== 'edufy-test-run:'.$run) {
            throw new LogicException('Showcase teardown requires a run-owned disposable clean-install database.');
        }

        $db->getSchemaBuilder()->drop('public_portal.shw_enrollment_order_sagas');
    }
};
