<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Boundary;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\IdempotencyRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** DDL-only class/process; no runtime-to-administrator reconnect. */
final class SchoolCommandMigrationTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_empty_schema_roundtrip_and_minimum_retention(): void
    {
        $migration = $this->migration();
        $migration->down();
        self::assertFalse(Schema::hasTable('org_wire_commands'));
        $migration->up();
        self::assertTrue(Schema::hasTable('org_wire_commands'));
        try {
            DB::transaction(fn () => $this->insert(200, 6));
            self::fail('Retention shorter than seven days must fail.');
        } catch (QueryException $error) {
            self::assertSame('23514', $error->getCode());
        }
    }

    public static function outcomes(): array
    {
        return ['used-success' => [200], 'pending-custody' => [202], 'terminal-error' => [409]];
    }

    #[DataProvider('outcomes')]
    public function test_pending_and_used_custody_cannot_be_reassigned_deleted_or_downgraded_after_retention(int $status): void
    {
        $operation = $this->insert($status, 7, 8);
        self::assertSame($status, app(IdempotencyRegistry::class)->find('moderation', $operation)?->status);
        foreach ([fn () => DB::table('org_wire_commands')->delete(), fn () => DB::table('org_wire_commands')->update(['input_hash' => hash('sha256', 'other')]), fn () => $this->migration()->down()] as $attempt) {
            try {
                DB::transaction($attempt);
                self::fail('Retained custody was discarded.');
            } catch (QueryException $error) {
                self::assertContains($error->getCode(), ['23514', 'P0001']);
            }
        }
        self::assertTrue(Schema::hasTable('org_wire_commands'));
        self::assertSame(1, DB::table('org_wire_commands')->count());
        self::assertSame(0, DB::transactionLevel());
    }

    private function insert(int $status, int $days, int $age = 0): string
    {
        $operation = (string) Str::uuid7();
        // 202 is schema-level custody only; none of these four endpoints introduces a pending wire protocol.
        DB::insert("INSERT INTO org_wire_commands (caller_service, operation_id, input_hash, authorization_binding, http_status, response_body, retain_until, created_at)
            VALUES ('moderation', ?, ?, 'service:moderation', ?, ?::jsonb, statement_timestamp() + CAST(? AS integer) * interval '1 day', statement_timestamp() - CAST(? AS integer) * interval '1 day')",
            [$operation, hash('sha256', 'retained'), $status, json_encode(['operation_id' => $operation, 'status' => $status === 202 ? 'pending' : 'done', 'revision' => null, 'data' => (object) []]), $days - $age, $age]);

        return $operation;
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 3).'/database/migrations/2026_10_17_020000_create_org_wire_commands.php';
    }
}
