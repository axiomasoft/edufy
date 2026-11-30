<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Messenger\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        DB::statement('ALTER TABLE community.msg_bridge_events ALTER COLUMN event_id TYPE VARCHAR(36) USING rtrim(event_id)');
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        DB::transaction(static function (): void {
            DB::statement('LOCK TABLE community.msg_bridge_events IN ACCESS EXCLUSIVE MODE');
            $wide = DB::table('community.msg_bridge_events')->whereRaw('char_length(event_id) > 26');
            if ($wide->exists()) {
                $runId = getenv('TEST_RUN_ID');
                if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($runId)
                    || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $runId) !== 1
                    || ! in_array('migrate:reset', $_SERVER['argv'] ?? [], true)) {
                    throw new RuntimeException('Cannot narrow msg_bridge_events.event_id while wide IDs exist.');
                }
                $database = DB::selectOne("SELECT datname, shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()");
                if ($database?->datname !== 'edufy_clean_'.$runId || $database->marker !== 'edufy-test-run:'.$runId) {
                    throw new RuntimeException('Refusing to remove wide IDs outside the marked reset database.');
                }
                $wide->delete();
            }
            DB::statement('ALTER TABLE community.msg_bridge_events ALTER COLUMN event_id TYPE CHAR(26)');
        });
    }
};
