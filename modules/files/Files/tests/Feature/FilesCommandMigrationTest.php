<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\CanonicalReferenceDouble;
use Edufy\Wire\Server\IdempotencyRegistry;
use Files\Domain\Models\PreparedAttachment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** DDL only in its own application. Never switches a runtime connection back to an administrator for migration work. */
final class FilesCommandMigrationTest extends ServiceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        CanonicalReferenceDouble::accept();
    }

    public function test_empty_migration_can_downgrade_and_reinstall_and_terminal_rows_are_immutable_beyond_retention(): void
    {
        $statusMigration = $this->statusMigration();
        $statusMigration->down();
        $migration = $this->migration();
        $migration->down();
        $this->assertFalse(Schema::hasTable('att_wire_commands'));
        $migration->up();
        $statusMigration->up();
        $this->assertTrue(Schema::hasTable('att_wire_commands'));
        $operation = (string) Str::uuid7();
        // Historic terminal fixture: past the minimum window, with an unresolved owning obligation.
        DB::insert("INSERT INTO att_wire_commands (caller_service, operation_id, input_hash, authorization_binding, http_status, response_body, retain_until, created_at)
            VALUES ('school', ?, ?, 'service:school', 200, ?::jsonb, statement_timestamp() - interval '1 day', statement_timestamp() - interval '31 days')",
            [$operation, hash('sha256', 'historic-input'), json_encode(['operation_id' => $operation, 'status' => 'done', 'revision' => null, 'data' => (object) []])]);
        $stored = app(IdempotencyRegistry::class)->find('school', $operation);
        $this->assertSame(200, $stored?->status);
        $this->assertSame(hash('sha256', 'historic-input'), $stored?->inputHash);
        foreach ([
            fn () => DB::table('att_wire_commands')->where('operation_id', $operation)->delete(),
            fn () => DB::table('att_wire_commands')->where('operation_id', $operation)->update(['http_status' => 409]),
            fn () => $migration->down(),
        ] as $attempt) {
            $this->custodyRefused($attempt);
        }
        $this->assertTrue(Schema::hasTable('att_wire_commands'));
        $this->assertSame(1, DB::table('att_wire_commands')->count());
        $this->assertSame(0, DB::transactionLevel());
        try {
            DB::insert("INSERT INTO att_wire_commands (caller_service, operation_id, input_hash, authorization_binding, http_status, response_body, retain_until, created_at)
                VALUES ('school', ?, ?, 'service:school', 200, '{}'::jsonb, statement_timestamp() + interval '29 days', statement_timestamp())", [(string) Str::uuid7(), hash('sha256', 'short')]);
            $this->fail('A terminal outcome accepted less than the contract minimum retention.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('att_wire_commands_terminal', $error->getMessage());
        }
    }

    public function test_pending_and_consumed_prepare_custody_prevents_losing_the_caller_namespace(): void
    {
        $prepared = new PreparedAttachment;
        $prepared->forceFill([
            'id' => (string) Str::uuid7(), 'operation_id' => (string) Str::uuid7(), 'caller_service' => 'school',
            'object_type' => 'note', 'object_id' => (string) Str::uuid7(), 'actor_account_id' => (string) Str::uuid7(),
            'purpose' => 'attachments.prepare', 'scope_type' => 'school', 'scope_id' => (string) Str::uuid7(), 'expires_at' => now()->subDays(31),
        ])->save();
        $digest = hash('sha256', 'retained v1 status');
        $prepared->forceFill(['status_input_hash' => $digest])->save();
        $this->custodyRefused(fn () => $prepared->newQuery()->whereKey($prepared->id)->update(['status_input_hash' => hash('sha256', 'changed')]));
        $this->custodyRefused(fn () => $prepared->newQuery()->whereKey($prepared->id)->update(['status_input_hash' => null]));
        $this->custodyRefused(fn () => $this->statusMigration()->down());
        $this->assertSame($digest, $prepared->fresh()->status_input_hash);
        $this->custodyRefused(fn () => $this->migration()->down());
        $prepared->forceFill(['consumed_at' => now(), 'consumed_request_hash' => hash('sha256', 'used')])->save();
        $this->custodyRefused(fn () => $this->migration()->down());
        $this->assertSame(0, DB::table('att_wire_commands')->count());
        $this->assertTrue(Schema::hasTable('att_wire_commands'));
        $this->assertSame(1, PreparedAttachment::query()->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_10_17_003000_create_att_wire_commands.php';
    }

    private function statusMigration(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_12_02_000100_retain_prepare_status_input_hash.php';
    }

    private function custodyRefused(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Issued command or prepared custody was discarded.');
        } catch (QueryException $error) {
            $this->assertStringContainsString('custody', $error->getMessage());
        }
    }
}
