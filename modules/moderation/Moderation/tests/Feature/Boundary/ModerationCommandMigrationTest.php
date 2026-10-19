<?php

declare(strict_types=1);

namespace Moderation\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Server\IdempotencyRegistry;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Moderation\Domain\Models\ReportPreparation;
use PHPUnit\Framework\Attributes\DataProvider;

/** DDL-only application; no runtime-to-admin reconnect or restoration. */
final class ModerationCommandMigrationTest extends ServiceTestCase
{
    use CommittedDatabase;

    public function test_empty_schema_downgrades_reinstalls_and_terminal_custody_survives_minimum_retention(): void
    {
        $migration = $this->migration();
        $migration->down();
        self::assertFalse(Schema::hasTable('mod_wire_commands'));
        $migration->up();
        self::assertTrue(Schema::hasTable('mod_wire_admissions'));
        $operation = (string) Str::uuid7();
        DB::insert("INSERT INTO mod_wire_commands (caller_service, operation_id, input_hash, authorization_binding, http_status, response_body, retain_until, created_at)
            VALUES ('community', ?, ?, 'service:community', 200, ?::jsonb, statement_timestamp() - interval '1 day', statement_timestamp() - interval '8 days')",
            [$operation, hash('sha256', 'historic'), json_encode(['operation_id' => $operation, 'status' => 'done', 'revision' => null, 'data' => (object) []])]);
        self::assertSame(200, app(IdempotencyRegistry::class)->find('community', $operation)?->status);
        foreach ([fn () => DB::table('mod_wire_commands')->delete(), fn () => DB::table('mod_wire_commands')->update(['http_status' => 409]), fn () => $migration->down()] as $attempt) {
            $this->refused($attempt);
        }
        self::assertSame(1, DB::table('mod_wire_commands')->count());
        try {
            DB::insert("INSERT INTO mod_wire_commands (caller_service, operation_id, input_hash, authorization_binding, http_status, response_body, retain_until, created_at)
                VALUES ('community', ?, ?, 'service:community', 200, '{}'::jsonb, statement_timestamp() + interval '6 days', statement_timestamp())", [(string) Str::uuid7(), hash('sha256', 'short')]);
            self::fail('Minimum seven-day retention was not enforced.');
        } catch (QueryException $error) {
            self::assertSame('23514', $error->getCode());
        }
    }

    public function test_admitted_pending_operation_cannot_be_reassigned_deleted_or_downgraded(): void
    {
        DB::table('mod_wire_admissions')->insert(['caller_service' => 'community', 'operation_id' => (string) Str::uuid7(),
            'input_hash' => hash('sha256', 'admitted'), 'authorization_binding' => 'service:community', 'created_at' => now('UTC')->subDays(8)]);
        foreach ([fn () => DB::table('mod_wire_admissions')->delete(), fn () => DB::table('mod_wire_admissions')->update(['input_hash' => hash('sha256', 'other')]), fn () => $this->migration()->down()] as $attempt) {
            $this->refused($attempt);
        }
        self::assertSame(1, DB::table('mod_wire_admissions')->count());
        self::assertTrue(Schema::hasTable('mod_wire_commands'));
    }

    public static function phases(): array
    {
        return ['unknown' => ['started', null], 'prepared-success' => ['prepared', false], 'prepared-failure' => ['prepared', true]];
    }

    #[DataProvider('phases')]
    public function test_optional_report_handoff_custody_prevents_rollback_and_reassignment(string $phase, ?bool $failed): void
    {
        $school = (string) Str::uuid7();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $phase, $failed): void {
            ReportPreparation::query()->create(['source_key' => 'submit:'.hash('sha256', 'source'), 'school_id' => $school,
                'report_id' => (string) Str::uuid7(), 'preparation' => $phase, 'ai_failed' => $failed]);
            $this->refused(fn () => $this->migration()->down());
            $this->refused(fn () => ReportPreparation::query()->delete());
            $this->refused(fn () => ReportPreparation::query()->update(['report_id' => (string) Str::uuid7()]));
        });
        self::assertTrue(Schema::hasTable('mod_wire_commands'));
        self::assertSame(0, DB::transactionLevel());
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 3).'/database/migrations/2026_10_17_010000_create_mod_wire_commands.php';
    }

    private function refused(callable $attempt): void
    {
        try {
            DB::transaction($attempt);
            self::fail('Pending or used command custody was discarded.');
        } catch (QueryException $error) {
            self::assertContains($error->getCode(), ['23514', 'P0001']);
        }
    }
}
