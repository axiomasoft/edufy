<?php

declare(strict_types=1);

use AiCore\Infrastructure\Composition\OwnerAdmission;
use ControLLM\Database\ControLLMSchema;
use ControLLM\Schema\ControLLMSchemaSets;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        if (config('packman.schema.auto_load_migrations') !== false || ControLLMSchema::current() !== 'ai'
            || DB::scalar('SELECT current_schema()') !== 'ai' || ! $this->installationLogin()) {
            throw new LogicException('ControLLM requires the AiCore migrator and host-managed migrations.');
        }
        foreach (app('migrator')->paths() as $path) {
            if (preg_match('~/(?:vendor/axiomasoft/|\.private/)controllm~i', $path)) {
                throw new LogicException('Unexpected ControLLM package migration path.');
            }
        }
        $this->packageMigration()->up();
        DB::statement('ALTER TABLE ai.ai_run_executions ADD COLUMN attempt_dispatched boolean NOT NULL DEFAULT false,
            ADD COLUMN provider_reservation_id uuid UNIQUE, ADD COLUMN provider_attempt text, ADD COLUMN physical_call_id uuid,
            ADD COLUMN dispatch_request jsonb, ADD COLUMN dispatch_fence bigint, ADD COLUMN dispatch_state_version bigint, ADD COLUMN provider_receipt jsonb');
        DB::statement("ALTER TABLE ai.cllm_rate_cards ADD COLUMN wire_envelope jsonb DEFAULT nullif(current_setting('edufy.rate_card_envelope', true), '')::jsonb");
        DB::statement('ALTER TABLE ai.cllm_metering_records ADD COLUMN voice_dispatch_request jsonb,
            ADD COLUMN voice_dispatched boolean NOT NULL DEFAULT false, ADD COLUMN voice_session_ref text UNIQUE, ADD COLUMN voice_receipt jsonb');
        DB::statement('ALTER TABLE ai.ai_run_intents ADD COLUMN controllm_plan jsonb');
    }

    public function down(): void
    {
        $error = 'ControLLM teardown requires the current run-owned disposable clean-install database.';
        try {
            OwnerAdmission::require('ai.migrations.execute');
        } catch (Throwable $cause) {
            throw new LogicException($error, previous: $cause);
        }
        $runId = getenv('TEST_RUN_ID');
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($runId)
            || ! preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $runId)) {
            throw new LogicException($error);
        }

        $db = DB::connection();
        $identity = $db->selectOne(<<<'SQL'
            SELECT current_database() AS database_name, shobj_description(oid, 'pg_database') AS marker
            FROM pg_database WHERE datname = current_database()
            SQL);
        if ($identity?->database_name !== 'edufy_clean_'.$runId || $identity->marker !== 'edufy-test-run:'.$runId
            || $db->scalar('SELECT current_schema()') !== 'ai') {
            throw new LogicException($error);
        }

        if (ControLLMSchema::current() !== 'ai'
            || ! in_array($db->scalar('SELECT session_user'), ['ai_migrator', 'ai_maintenance'], true)) {
            throw new LogicException($error);
        }
        DB::statement('ALTER TABLE ai.ai_run_intents DROP COLUMN controllm_plan');
        DB::statement('ALTER TABLE ai.ai_run_executions DROP COLUMN attempt_dispatched, DROP COLUMN provider_reservation_id,
            DROP COLUMN provider_attempt, DROP COLUMN physical_call_id, DROP COLUMN dispatch_request, DROP COLUMN dispatch_fence, DROP COLUMN dispatch_state_version,
            DROP COLUMN provider_receipt');
        $this->packageMigration()->down();
    }

    private function installationLogin(): bool
    {
        if (DB::scalar('SELECT session_user') === 'ai_migrator') {
            return true;
        }

        // RefreshDatabase migrates as the owner of the guarded module-suite database.
        $run = getenv('TEST_RUN_ID');

        return app()->environment('testing') && getenv('EDUFY_TEST_DATABASE') === 'guarded'
            && is_string($run) && preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run)
            && DB::scalar(<<<'SQL'
                SELECT EXISTS (SELECT FROM pg_catalog.pg_database WHERE datname = current_database()
                    AND datname = ? AND pg_catalog.pg_get_userbyid(datdba) = session_user
                    AND pg_catalog.shobj_description(oid, 'pg_database') = ?)
                SQL, ['edufy_'.$run.'_test', 'edufy-test-run:'.$run]);
    }

    private function packageMigration(): Migration
    {
        return require ControLLMSchemaSets::migrationsPath().'/2026_11_29_000001_create_controllm_tables.php';
    }
};
