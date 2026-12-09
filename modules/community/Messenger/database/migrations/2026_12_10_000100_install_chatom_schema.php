<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Messenger\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        if (config('packman.schema.auto_load_migrations') !== false) {
            throw new LogicException('Messenger requires explicit Chatom schema management.');
        }
        foreach (app('migrator')->paths() as $path) {
            if (preg_match('~/(?:chatom(?:-[^/]+)?)(?:/|$)~', str_replace('\\', '/', $path)) === 1) {
                throw new LogicException('Chatom migration paths must stay outside the Laravel migrator.');
            }
        }

        $schema = $this->managedSchema();
        $runner = app(SchemaStepRunner::class);
        foreach ($schema->plan() as $step) {
            $runner->up($step->space, $step->component, $step->step);
        }
        foreach ($schema->plan() as $step) {
            $runner->recordInRegistry($step->space, $step->component, $step->step);
        }

        Schema::create('msg_erasure_receipts', function (Blueprint $table): void {
            $table->uuid('request_id')->primary();
            $table->string('tenant_id', 128);
            $table->uuid('authorization_id');
            $table->uuid('subject_user_id');
            $table->string('scope_kind', 16);
            $table->jsonb('spaces_scanned');
            $table->unsignedInteger('messages_purged');
            $table->unsignedInteger('tombstones_written');
            $table->timestampTz('completed_at');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        $runId = getenv('TEST_RUN_ID');
        $error = 'Chatom teardown requires the current run-owned disposable clean-install database.';
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($runId)
            || preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $runId) !== 1) {
            throw new LogicException($error);
        }

        $identity = DB::selectOne(<<<'SQL'
            SELECT current_database() AS database_name, shobj_description(oid, 'pg_database') AS marker
            FROM pg_database WHERE datname = current_database()
            SQL);
        if ($identity?->database_name !== 'edufy_clean_'.$runId || $identity->marker !== 'edufy-test-run:'.$runId) {
            throw new LogicException($error);
        }

        $schema = $this->managedSchema();
        $runner = app(SchemaStepRunner::class);
        foreach (array_reverse($schema->plan()) as $step) {
            $runner->down($step->space, $step->component, $step->step);
        }
        Schema::drop('msg_erasure_receipts');
    }

    private function managedSchema(): CompiledSchema
    {
        $schema = app(CompiledSchema::class);
        $spaceIds = array_keys($schema->spaces);
        sort($spaceIds);
        if ($spaceIds !== ['default', 'forum']) {
            throw new LogicException('Messenger schema requires the default and forum spaces.');
        }
        foreach ($schema->spaces as $space) {
            if ($space->connection !== DB::connection()->getName()) {
                throw new LogicException('Chatom schema must use the community migration connection.');
            }
        }

        return $schema;
    }
};
