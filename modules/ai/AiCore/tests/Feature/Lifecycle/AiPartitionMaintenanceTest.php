<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Lifecycle;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Ports\Platform\PartitionRetentionPort;
use AiCore\Application\Ports\Platform\RetentionDays;
use AiCore\Application\Ports\Platform\RetentionHoldFacts;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Infrastructure\Lifecycle\AiTaskPayloadRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\LocalAiPartitionRetention;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\RetentionResult;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LogicException;
use Mockery;

final class AiPartitionMaintenanceTest extends ServiceTestCase
{
    use CommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('ai', DB::scalar('SELECT current_schema()'));
        DB::unprepared(<<<'SQL'
            DO $$ BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'ai_maintenance') THEN CREATE ROLE ai_maintenance LOGIN; END IF;
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'ai_runtime') THEN CREATE ROLE ai_runtime LOGIN; END IF;
            END $$;
            GRANT USAGE, CREATE ON SCHEMA ai TO ai_maintenance;
            GRANT USAGE ON SCHEMA ai TO ai_runtime;
            GRANT SELECT, INSERT, UPDATE, DELETE ON ai.ai_partition_maintenance_steps TO ai_runtime;
            GRANT SELECT, REFERENCES ON ai.ai_tasks TO ai_maintenance;
            GRANT EXECUTE ON FUNCTION ai.k1_guard_canonical_reference() TO ai_maintenance;
            ALTER TABLE ai.ai_task_payloads OWNER TO ai_maintenance;
            ALTER TABLE ai.ai_partition_maintenance_steps OWNER TO ai_maintenance;
            SQL);
        foreach (DB::select("SELECT inhrelid::regclass AS child FROM pg_inherits WHERE inhparent = 'ai.ai_task_payloads'::regclass") as $row) {
            DB::statement("ALTER TABLE {$row->child} OWNER TO ai_maintenance");
        }
        DB::statement('SET SESSION AUTHORIZATION ai_maintenance');
        DB::statement("CREATE TABLE ai.payloads_expired PARTITION OF ai.ai_task_payloads FOR VALUES FROM ('2000-01-03') TO ('2000-01-10')");
    }

    protected function tearDown(): void
    {
        try {
            DB::statement('RESET SESSION AUTHORIZATION');
        } finally {
            parent::tearDown();
        }
    }

    public function test_runtime_cannot_purge_ensure_or_finalize(): void
    {
        $this->purge(fn () => 'retention');
        DB::statement('SET SESSION AUTHORIZATION ai_runtime');
        self::assertSame(0, DB::table('ai.ai_partition_maintenance_steps')->update(['relation_oid' => 0]));
        $maintenance = app(EnsureTaskPartitions::class);
        foreach ([fn () => $this->purge(), $maintenance->execute(...), $maintenance->recoverPendingDetaches(...)] as $operation) {
            try {
                $operation();
                self::fail('Runtime entered AI partition maintenance.');
            } catch (LogicException $error) {
                self::assertSame('ai_runtime is refused before partition DDL.', $error->getMessage());
            }
        }
    }

    public function test_transaction_is_refused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('outside a SQL transaction');
        DB::transaction(fn () => $this->purge());
    }

    public function test_transaction_opened_directly_on_the_connection_is_refused(): void
    {
        $pdo = DB::connection()->getPdo();
        $pdo->beginTransaction();
        try {
            self::assertSame(0, DB::transactionLevel());
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('outside a SQL transaction');
            $this->purge();
        } finally {
            $pdo->rollBack();
        }
    }

    public function test_only_the_ai_parent_in_platform_context_is_admitted(): void
    {
        $port = app(PartitionRetentionPort::class);
        self::assertInstanceOf(LocalAiPartitionRetention::class, $port);
        try {
            $port->purge('audit_log', CarbonImmutable::now(), fn () => null);
            self::fail('Foreign parent accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('only allowed for ai_task_payloads', $error->getMessage());
        }
        app(TenantContext::class)->clear();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('requires platform context');
        $port->purge('ai_task_payloads', CarbonImmutable::now(), fn () => null);
    }

    public function test_default_partition_refuses_detach_and_restores_timeout(): void
    {
        DB::statement('CREATE TABLE ai.payloads_default PARTITION OF ai.ai_task_payloads DEFAULT');
        DB::statement("SET lock_timeout = '7s'");
        try {
            $this->purge();
            self::fail('DEFAULT partition accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('DEFAULT partition', $error->getMessage());
        }
        self::assertSame('7s', DB::scalar('SHOW lock_timeout'));
        self::assertFalse($this->pending());
        self::assertNotNull(DB::scalar("SELECT to_regclass('ai.payloads_default')"));
    }

    public function test_expired_partition_is_detached_concurrently_and_dropped_once(): void
    {
        $detach = [];
        DB::listen(function (QueryExecuted $query) use (&$detach): void {
            if (str_starts_with($query->sql, 'ALTER TABLE') && str_contains($query->sql, 'DETACH PARTITION')) {
                $detach[] = [$query->sql, DB::transactionLevel()];
            }
        });
        self::assertSame(1, $this->purge()->purged);
        self::assertSame([['ALTER TABLE ai.ai_task_payloads DETACH PARTITION ai."payloads_expired" CONCURRENTLY', 0]], $detach);
        self::assertNull(DB::scalar("SELECT to_regclass('ai.payloads_expired')"));
        $step = $this->step();
        self::assertSame('dropped', $step->status);
        self::assertNotNull($step->detached_at);
        self::assertNotNull($step->dropped_at);
        self::assertSame(0, $this->purge()->purged);
    }

    public function test_interrupted_concurrent_detach_is_finalized_and_purged_on_retry(): void
    {
        $this->interruptDetach();
        $finalizeLevels = [];
        DB::listen(function (QueryExecuted $query) use (&$finalizeLevels): void {
            if (str_ends_with($query->sql, ' FINALIZE')) {
                $finalizeLevels[] = DB::transactionLevel();
            }
        });
        self::assertSame(1, $this->purge()->purged);
        self::assertSame([0], $finalizeLevels);
        self::assertSame('dropped', $this->step()->status);
    }

    public function test_command_can_finalize_without_dropping_and_ensure_is_idempotent(): void
    {
        $this->interruptDetach();
        self::assertSame(0, Artisan::call('ai:ensure-partitions', ['--finalize-pending' => true]));
        self::assertSame('1', trim(Artisan::output()));
        self::assertSame('detached', $this->step()->status);
        self::assertSame('finalize', $this->step()->last_action);
        self::assertNull($this->pending());
        self::assertNotNull(DB::scalar("SELECT to_regclass('ai.payloads_expired')"));
        self::assertSame(0, Artisan::call('ai:ensure-partitions'));
        self::assertSame(0, Artisan::call('ai:ensure-partitions'));
        self::assertSame('0', trim(Artisan::output()));
    }

    public function test_finalize_failure_is_journaled_and_can_be_retried(): void
    {
        $this->interruptDetach();
        $maintenance = app(EnsureTaskPartitions::class);
        $reader = DB::build(config('database.connections.pgsql'));
        $reader->beginTransaction();
        try {
            $reader->statement('LOCK TABLE ai.payloads_expired IN ACCESS SHARE MODE');
            $this->platform(fn () => $maintenance->recoverPendingDetaches());
            self::fail('FINALIZE did not wait for the reader.');
        } catch (QueryException $error) {
            self::assertSame('55P03', (string) $error->getCode());
            self::assertStringEndsWith(' FINALIZE', $error->getSql());
            self::assertSame($error->getMessage(), $this->step()->last_error);
        } finally {
            $reader->rollBack();
            $reader->disconnect();
        }

        self::assertTrue($this->pending());
        self::assertSame(1, $this->platform(fn () => $maintenance->recoverPendingDetaches()));
        self::assertNull($this->step()->last_error);
    }

    public function test_phase_c_failure_preserves_finalized_step_and_can_be_retried(): void
    {
        $this->interruptDetach();
        self::assertSame(1, $this->platform(fn () => app(EnsureTaskPartitions::class)->recoverPendingDetaches()));
        $detached = $this->step();
        $calls = 0;
        try {
            $this->purge(function () use (&$calls) {
                if (++$calls === 2) {
                    throw new LogicException('Phase C guard failed.');
                }

                return null;
            });
            self::fail('Phase C guard failure did not propagate.');
        } catch (LogicException $error) {
            self::assertSame('Phase C guard failed.', $error->getMessage());
        }
        $failed = $this->step();
        self::assertSame('detached', $failed->status);
        self::assertSame('finalize', $failed->last_action);
        self::assertSame($detached->detached_at, $failed->detached_at);
        self::assertSame('Phase C guard failed.', $failed->last_error);
        self::assertSame(1, $this->purge()->purged);
        self::assertNull($this->step()->last_error);
    }

    public function test_hold_after_detach_reattaches_the_original_oid_and_bounds(): void
    {
        $before = $this->bounds();
        $observed = [];
        $result = $this->purge(function () use (&$observed) {
            $observed[] = $this->pending();

            return count($observed) === 2 ? 'legal_hold' : null;
        });
        self::assertSame([false, null], $observed);
        self::assertSame(['legal_hold' => 1], $result->skipped);
        self::assertSame(0, $result->purged);
        self::assertEquals($before, $this->bounds());
        self::assertSame('attached', $this->step()->status);
        self::assertSame('legal_hold', $this->step()->last_skip_reason);
        self::assertSame('reattached_before_drop', $this->step()->last_action);
    }

    public function test_hold_on_pending_child_finalizes_and_reattaches(): void
    {
        $this->interruptDetach();
        self::assertSame(['legal_hold' => 1], $this->purge(fn () => 'legal_hold')->skipped);
        self::assertFalse($this->pending());
        self::assertSame('reattached_after_guard_skip', $this->step()->last_action);
    }

    public function test_journal_oid_mismatch_refuses_even_if_name_and_bounds_match(): void
    {
        $this->purge(fn () => 'retention');
        DB::table('ai.ai_partition_maintenance_steps')->where('partition_name', 'payloads_expired')->update(['relation_oid' => 0]);
        try {
            $this->purge();
            self::fail('Changed journal OID accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('Partition OID mismatch', $error->getMessage());
        }
        self::assertFalse($this->pending());
    }

    public function test_replacement_after_detach_survives_the_final_oid_check(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if (str_ends_with($query->sql, ' CONCURRENTLY')) {
                DB::statement('ALTER TABLE ai.payloads_expired RENAME TO original_child');
                DB::statement('CREATE TABLE ai.payloads_expired (id integer)');
            }
        });
        try {
            $this->purge();
            self::fail('Replaced detached child accepted.');
        } catch (LogicException $error) {
            self::assertStringContainsString('Partition OID mismatch', $error->getMessage());
        }
        self::assertNotNull(DB::scalar("SELECT to_regclass('ai.payloads_expired')"));
        self::assertSame((int) $this->step()->relation_oid, (int) DB::scalar("SELECT 'ai.original_child'::regclass::oid"));
    }

    public function test_policy_checks_unavailable_hold_facts_and_both_row_identities_before_drop(): void
    {
        DB::statement('RESET SESSION AUTHORIZATION');
        $payload = $this->platform(fn () => AiTaskPayload::factory()->create(['created_at' => '2000-01-05']));
        DB::statement('SET SESSION AUTHORIZATION ai_maintenance');
        $days = Mockery::mock(RetentionDays::class);
        $days->shouldReceive('days')->andReturn(30);

        // The production policy gate is closed pending Platform integration. Admit only this fixture policy.
        $base = base_path();
        $fixture = TestResourceGuard::storageRoot().'/partition-policy';
        $catalog = $fixture.'/bootstrap/catalog';
        if (! is_dir($catalog)) {
            mkdir($catalog, 0700, true);
        }
        file_put_contents($catalog.'/capabilities.json', json_encode(['capabilities' => [
            'ai.infrastructure.lifecycle.aitaskpayloadretentionpolicy.purge' => ['available' => true, 'owner' => 'ai'],
        ]], JSON_THROW_ON_ERROR));
        app()->setBasePath($fixture);
        try {
            $at = CarbonImmutable::parse('2010-01-01 UTC');
            $policy = new AiTaskPayloadRetentionPolicy(retention: $days);
            self::assertSame(['capability_unavailable' => 1], $this->platform(fn () => $policy->purge($at))->skipped);
            self::assertFalse($this->pending());

            $holds = Mockery::mock(RetentionHoldFacts::class);
            $holds->shouldReceive('skipReason')->with(AiTaskPayload::class, $payload->id)->twice()->andReturn(null);
            $holds->shouldReceive('skipReason')->with(AiTask::class, $payload->ai_task_id)->twice()->andReturn(null, 'legal_hold');
            $policy = new AiTaskPayloadRetentionPolicy(retention: $days, holds: $holds);
            self::assertSame(['legal_hold' => 1], $this->platform(fn () => $policy->purge($at))->skipped);
            self::assertFalse($this->pending());
            self::assertSame('reattached_before_drop', $this->step()->last_action);
            self::assertTrue(DB::table('ai.ai_task_payloads')->where('id', $payload->id)->exists());
        } finally {
            app()->setBasePath($base);
        }
    }

    private function interruptDetach(): void
    {
        $reader = DB::build(config('database.connections.pgsql'));
        $reader->beginTransaction();
        $timeout = DB::scalar('SHOW statement_timeout');
        try {
            $reader->select('SELECT 1 FROM ai.ai_task_payloads LIMIT 1');
            DB::statement("SET statement_timeout = '750ms'");
            try {
                $this->purge();
                self::fail('The concurrent detach did not wait for the reader.');
            } catch (QueryException $error) {
                self::assertSame('57014', (string) $error->getCode());
                self::assertStringContainsString('CONCURRENTLY', $error->getSql());
                self::assertSame($error->getMessage(), $this->step()->last_error);
            }
        } finally {
            $reader->rollBack();
            $reader->disconnect();
            DB::selectOne("SELECT set_config('statement_timeout', ?, false)", [$timeout]);
        }
        self::assertTrue($this->pending());
        self::assertSame('detaching', $this->step()->status);
    }

    private function platform(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $operation);
    }

    private function purge(?callable $guard = null): RetentionResult
    {
        return $this->platform(fn () => app(PartitionRetentionPort::class)->purge(
            'ai_task_payloads', CarbonImmutable::parse('2010-01-01 UTC'), $guard ?? fn () => null,
        ));
    }

    private function step(): object
    {
        return DB::table('ai.ai_partition_maintenance_steps')->where('partition_name', 'payloads_expired')->sole();
    }

    private function pending(): ?bool
    {
        return DB::scalar("SELECT inhdetachpending FROM pg_inherits WHERE inhparent = 'ai.ai_task_payloads'::regclass AND inhrelid = to_regclass('ai.payloads_expired')");
    }

    private function bounds(): object
    {
        return DB::selectOne("SELECT oid, pg_get_expr(relpartbound, oid) AS bounds FROM pg_class WHERE oid = 'ai.payloads_expired'::regclass");
    }
}
