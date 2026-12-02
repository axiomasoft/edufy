<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Lifecycle;

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use LogicException;
use PDOException;
use Platform\Application\Lifecycle\PolicyDestructiveIntents;
use Platform\Application\Settings\SettingsCatalog;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

final class PolicyDestructiveIntentsTest extends ServiceTestCase
{
    use DatabaseMigrations;

    private string $school;

    private string $operation;

    private string $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        $this->school = (string) Str::uuid();
        $this->operation = (string) Str::uuid();
        $this->batch = hash('sha256', 'immutable owner batch');
        config(['database.connections.intent_peer' => config('database.connections.'.DB::getDefaultConnection())]);
        $this->peer()->statement("SET lock_timeout = '200ms'");
        $this->peer()->statement("SET statement_timeout = '3s'");
    }

    protected function tearDown(): void
    {
        while ($this->peer()->transactionLevel() > 0) {
            $this->peer()->rollBack();
        }
        // Only the disposable run database's schema owner can erase test custody before migrate:rollback.
        $this->sql('ALTER TABLE retention_policy_intents DISABLE TRIGGER retention_policy_intent_custody');
        $this->sql('DELETE FROM retention_policy_intents');
        $this->sql('ALTER TABLE retention_policy_intents ENABLE TRIGGER retention_policy_intent_custody');
        DB::purge('intent_peer');
        parent::tearDown();
    }

    public function test_retry_preserves_exact_identity_snapshot_and_terminal_outcome(): void
    {
        $first = $this->acquire();
        self::assertSame($first, $this->acquire());
        self::assertSame('in_flight', $first['status']);
        self::assertSame(365, $first['retention_days']);
        self::assertSame(['school' => $this->school], $first['scope_ids']);
        self::assertContains('value:ntf.retention_days:school:'.$this->school, $first['guards']);
        $this->refuses(fn () => $this->inSchool(fn () => app(PolicyDestructiveIntents::class)
            ->acquire($this->operation, 'ntf.retention_days', hash('sha256', 'different batch'))), 'reused');
        $this->refuses(fn () => $this->inSchool(fn () => app(PolicyDestructiveIntents::class)
            ->acquire($this->operation, 'audit.retention_days', $this->batch)), 'reused');
        $done = $this->complete();
        self::assertSame($done, $this->complete());
        self::assertSame($done, $this->acquire(), 'A terminal retry must not reacquire or authorize new work.');
        $this->refuses(fn () => $this->complete('not_executed'), 'cannot be changed');
        $this->refuses(fn () => $this->inSchool(fn () => app(PolicyDestructiveIntents::class)
            ->complete($this->operation, $this->batch, 'completed', hash('sha256', 'different receipt'))), 'cannot be changed');
        $this->inPlatform(fn () => app(SettingsPort::class)->put('ntf.retention_days', 'platform', null, 500));
        self::assertSame(365, $this->acquire()['retention_days'], 'Retries must not silently re-resolve a different policy.');
    }

    public function test_matching_owner_writes_refuse_while_other_tenants_and_policies_can_write(): void
    {
        $this->inPlatform(fn () => app(SettingsPort::class)->put('ntf.retention_days', 'platform', null, 90));
        $this->acquire();
        $this->sqlRefuses(fn () => $this->inSchool(fn () => app(SettingsPort::class)
            ->put('ntf.retention_days', 'school', $this->school, 180)));
        $this->sqlRefuses(fn () => $this->inPlatform(fn () => app(SettingsPort::class)
            ->forget('ntf.retention_days', 'platform', null)));
        $this->sqlRefuses(fn () => $this->inPlatform(fn () => app(SettingsPort::class)
            ->put('ntf.retention_days', 'platform', null, 180)));
        $other = (string) Str::uuid();
        app(TenantContext::class)->runFor(new TenantKey('school', $other), fn () => app(SettingsPort::class)
            ->put('ntf.retention_days', 'school', $other, 180));
        $this->inPlatform(fn () => app(SettingsPort::class)->put('audit.retention_days', 'platform', null, 3650));
        $this->complete('not_executed');
        $this->inSchool(fn () => app(SettingsPort::class)->put('ntf.retention_days', 'school', $this->school, 180));
    }

    public function test_direct_sql_floor_catalog_levels_and_ancestry_writes_cannot_bypass_intent(): void
    {
        $region = (string) Str::uuid();
        $country = (string) Str::uuid();
        $other = (string) Str::uuid();
        foreach (['region' => $region, 'country' => $country] as $level => $id) {
            app(SettingsPort::class)->registerScope($level, fn (string $scope): bool => $scope === $id || $scope === $other);
        }
        $schoolEdge = $this->edge('school', $this->school, 'region', $region);
        $this->edge('region', $region, 'country', $country);
        $otherEdge = $this->edge('school', $other, 'country', $other);
        $this->inPlatform(fn () => app(SettingsPort::class)->put('privacy.att_retention_floor_days', 'country', $country, 900));
        // Catalog synchronization will need to repair this drift, without changing the canonical policy read.
        $this->sql("UPDATE set_definitions SET description = 'projection drift' WHERE key = 'privacy.att_retention_days'");
        $record = $this->acquire('privacy.att_retention_days');
        self::assertSame(900, $record['retention_days']);
        self::assertSame($country, $record['scope_ids']['country']);
        $this->sqlRefuses(fn () => $this->inPlatform(fn () => app(SettingsCatalog::class)->synchronize()));
        foreach ([
            ["UPDATE set_values SET value = '1000'::jsonb WHERE definition_key = 'privacy.att_retention_floor_days'"],
            ["DELETE FROM set_values WHERE definition_key = 'privacy.att_retention_floor_days'"],
            ["UPDATE set_values SET scope_id = ? WHERE definition_key = 'privacy.att_retention_floor_days'", [$other]],
            ["UPDATE set_definitions SET default_value = '1000'::jsonb WHERE key = 'privacy.att_retention_days'"],
            ["UPDATE set_definitions SET is_active = false WHERE key = 'privacy.att_retention_floor_days'"],
            ["UPDATE set_scope_levels SET is_active = false WHERE key = 'region'"],
            ['DELETE FROM set_scope_ancestry WHERE id = ?', [$schoolEdge]],
            ['UPDATE set_scope_ancestry SET child_id = ? WHERE id = ?', [$other, $schoolEdge]],
            ['UPDATE set_scope_ancestry SET child_id = ? WHERE id = ?', [$this->school, $otherEdge]],
            ["INSERT INTO set_scope_ancestry (id, child_level, child_id, parent_level, parent_id) VALUES (?, 'country', ?, 'region', ?)", [(string) Str::uuid(), $country, $other]],
            ["INSERT INTO set_values (id, definition_key, scope_level, scope_type, scope_id, value, schema_version, revision) VALUES (?, 'privacy.att_retention_floor_days', 'region', 'regions', ?, '1000', 1, nextval('set_value_revisions'))", [(string) Str::uuid(), $region]],
        ] as $case) {
            [$sql, $bindings] = array_pad($case, 2, []);
            $this->sqlRefuses(fn () => $this->sql($sql, $bindings));
        }
        $this->sql('DELETE FROM set_scope_ancestry WHERE id = ?', [$otherEdge]);
        $this->sql("UPDATE set_definitions SET description = 'unrelated' WHERE key = 'audit.retention_days'");
        $this->complete();
        $this->inPlatform(fn () => app(SettingsCatalog::class)->synchronize());
    }

    public function test_writer_waiting_inside_sql_statement_sees_the_committed_intent(): void
    {
        $token = bin2hex(random_bytes(6));
        $input = new InputStream;
        $worker = new Process([PHP_BINARY, __DIR__.'/Fixtures/policy-intent-writer.php', $token], input: $input, timeout: 30);
        $started = false;
        Event::listen(QueryExecuted::class, function (QueryExecuted $event) use ($input, $worker, $token, &$started): void {
            if ($started || ! str_starts_with($event->sql, 'insert into "retention_policy_intents"')) {
                return;
            }
            $started = true;
            $input->write("write\n");
            $input->close();
            $deadline = microtime(true) + 5;
            do {
                $row = $this->peer()->selectOne("SELECT count(*) AS n FROM pg_stat_activity WHERE application_name = ? AND wait_event = 'advisory'", ['policy-intent-'.$token]);
                if ((int) $row->n === 1) {
                    return;
                }
                usleep(10000);
            } while ($worker->isRunning() && microtime(true) < $deadline);
            self::fail('The competing SQL writer did not reach the advisory-lock wait: '.$worker->getOutput().$worker->getErrorOutput());
        });
        try {
            // Boot the independent owner connection before holding the policy lock.
            $worker->start();
            while ($worker->isRunning() && ! str_contains($worker->getOutput(), "READY\n")) {
                $worker->checkTimeout();
                usleep(10000);
            }
            self::assertStringContainsString("READY\n", $worker->getOutput(), $worker->getErrorOutput());
            $this->acquire();
            self::assertTrue($started);
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertStringContainsString('55P03', $worker->getOutput());
            self::assertStringContainsString('blocked by in-flight intent', $worker->getOutput());
            self::assertStringNotContainsString('WROTE', $worker->getOutput());
        } finally {
            $worker->stop(0);
        }
    }

    public function test_acquisition_refuses_an_in_flight_writer_then_resolves_its_committed_value(): void
    {
        $this->peer()->beginTransaction();
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('intent_peer');
        try {
            $this->inPlatform(fn () => app(SettingsPort::class)->put('ntf.retention_days', 'platform', null, 123));
        } finally {
            DB::setDefaultConnection($previous);
        }
        $this->refuses(fn () => $this->acquire(), 'writer is busy');
        $this->peer()->commit();
        self::assertSame(123, $this->acquire()['retention_days']);
    }

    public function test_ambiguous_acquire_and_completion_responses_recover_by_the_same_identity(): void
    {
        $loseResponse = true;
        Event::listen(TransactionCommitted::class, function () use (&$loseResponse): void {
            if ($loseResponse) {
                $loseResponse = false;
                throw new RuntimeException('Committed response was lost.');
            }
        });
        try {
            $this->acquire();
            self::fail('Expected an ambiguous commit response.');
        } catch (RuntimeException $error) {
            self::assertSame('Committed response was lost.', $error->getMessage());
        }
        self::assertSame('in_flight', $this->acquire()['status']);
        $this->sqlRefuses(fn () => $this->sql("UPDATE set_definitions SET description = 'unsafe' WHERE key = 'ntf.retention_days'"));
        $loseResponse = true;
        try {
            $this->complete();
            self::fail('Expected an ambiguous completion response.');
        } catch (RuntimeException $error) {
            self::assertSame('Committed response was lost.', $error->getMessage());
        }
        self::assertSame('completed', $this->complete()['status']);
        self::assertSame('completed', $this->acquire()['status']);
    }

    public function test_backend_loss_and_elapsed_time_leave_uncertain_work_blocking_after_recovery(): void
    {
        $record = $this->acquire();
        $pid = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
        $this->peer()->select('SELECT pg_terminate_backend(?)', [$pid]);
        DB::purge();
        $this->travel(3650)->days();
        self::assertSame($record, $this->acquire());
        $this->sqlRefuses(fn () => $this->sql("UPDATE set_definitions SET description = 'expired?' WHERE key = 'ntf.retention_days'"));
        $this->refuses(fn () => $this->complete('uncertain'), 'explicit known outcome');
        $this->complete('not_executed');
        $this->sql("UPDATE set_definitions SET description = 'recovered' WHERE key = 'ntf.retention_days'");
    }

    public function test_stale_repeatable_read_and_serializable_writers_are_refused(): void
    {
        foreach (['REPEATABLE READ', 'SERIALIZABLE'] as $isolation) {
            $this->peer()->beginTransaction();
            $this->peer()->statement('SET TRANSACTION ISOLATION LEVEL '.$isolation);
            $this->peer()->select('SELECT 1');
            $this->acquire();
            $this->sqlRefuses(fn () => $this->sql("UPDATE set_definitions SET description = 'stale' WHERE key = 'ntf.retention_days'"), '40001');
            $this->peer()->rollBack();
        }
    }

    public function test_identity_scope_and_custody_cannot_be_rewritten_or_deleted(): void
    {
        $this->acquire();
        foreach ([
            ["UPDATE retention_policy_intents SET guards = '[]'::jsonb WHERE operation_id = ?", [$this->operation]],
            ['UPDATE retention_policy_intents SET school_id = ? WHERE operation_id = ?', [(string) Str::uuid(), $this->operation]],
            ['DELETE FROM retention_policy_intents WHERE operation_id = ?', [$this->operation]],
            ['TRUNCATE retention_policy_intents'],
            ['TRUNCATE set_values'],
        ] as $case) {
            [$sql, $bindings] = array_pad($case, 2, []);
            $this->sqlRefuses(fn () => $this->sql($sql, $bindings), '55000');
        }
        $this->complete();
        $this->sqlRefuses(fn () => $this->sql("UPDATE retention_policy_intents SET status = 'in_flight', completed_at = NULL, completion_receipt_hash = NULL WHERE operation_id = ?", [$this->operation]), '55000');
        $this->sqlRefuses(fn () => $this->sql('TRUNCATE retention_policy_intents'), '55000');
    }

    public function test_scope_and_completion_input_cannot_clear_another_operation(): void
    {
        $this->acquire();
        $this->refuses(fn () => $this->inPlatform(fn () => app(PolicyDestructiveIntents::class)
            ->acquire($this->operation, 'ntf.retention_days', $this->batch)), 'explicit school');
        $other = (string) Str::uuid();
        $this->refuses(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $other), fn () => app(PolicyDestructiveIntents::class)
            ->complete($this->operation, $this->batch, 'completed', hash('sha256', 'receipt'))), 'does not match');
        $this->sqlRefuses(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $other), fn () => app(PolicyDestructiveIntents::class)
            ->acquire($this->operation, 'ntf.retention_days', $this->batch)), '23505');
        $this->refuses(fn () => $this->inSchool(fn () => app(PolicyDestructiveIntents::class)
            ->complete($this->operation, hash('sha256', 'wrong batch'), 'completed', hash('sha256', 'receipt'))), 'does not match');
        $this->refuses(fn () => $this->inSchool(fn () => app(PolicyDestructiveIntents::class)
            ->complete($this->operation, $this->batch, 'completed', '')), 'receipt hash');
        self::assertSame('in_flight', $this->acquire()['status']);
    }

    public function test_database_rejects_a_scope_with_a_null_school_binding(): void
    {
        $this->acquire();
        $this->sqlRefuses(fn () => $this->sql(<<<'SQL'
INSERT INTO retention_policy_intents (operation_id, school_id, policy_key, batch_hash, retention_days, scope_ids, guards, status, created_at)
SELECT ?, school_id, policy_key, batch_hash, retention_days, jsonb_build_object('school', NULL), guards, 'in_flight', created_at
FROM retention_policy_intents WHERE operation_id = ?
SQL, [(string) Str::uuid(), $this->operation]), '23514');
    }

    public function test_rollback_refuses_to_discard_unresolved_or_terminal_custody(): void
    {
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_10_28_010000_create_retention_policy_intents.php';
        $this->acquire();
        foreach (['in_flight', 'completed'] as $state) {
            if ($state === 'completed') {
                $this->complete();
            }
            DB::beginTransaction();
            try {
                $this->sqlRefuses(fn () => $migration->down(), '23514');
            } finally {
                DB::rollBack();
            }
            self::assertSame($state, $this->acquire()['status']);
        }
    }

    public function test_outer_transactions_and_external_ancestry_are_not_persistent_proofs(): void
    {
        DB::beginTransaction();
        try {
            $this->refuses(fn () => $this->acquire(), 'commit independently');
        } finally {
            DB::rollBack();
        }
        app(SettingsPort::class)->registerParents('school', fn (): array => []);
        $this->refuses(fn () => $this->acquire(), 'external ancestry');
    }

    public function test_outstanding_work_is_bounded_and_one_completion_does_not_release_other_intents(): void
    {
        $first = $this->operation;
        $this->acquire();
        for ($i = 1; $i < 16; $i++) {
            $this->operation = (string) Str::uuid();
            $this->acquire();
        }
        $last = $this->operation;
        $this->operation = (string) Str::uuid();
        $this->refuses(fn () => $this->acquire(), 'capacity is exhausted');
        $this->operation = $first;
        $this->complete('not_executed');
        $this->sqlRefuses(fn () => $this->sql("UPDATE set_definitions SET description = 'still blocked' WHERE key = 'ntf.retention_days'"));
        $this->operation = $last;
        self::assertSame('in_flight', $this->acquire()['status'], 'Existing retries must work even at capacity.');
        $this->operation = (string) Str::uuid();
        self::assertSame('in_flight', $this->acquire()['status']);
    }

    private function acquire(string $key = 'ntf.retention_days'): array
    {
        return $this->inSchool(fn () => app(PolicyDestructiveIntents::class)->acquire($this->operation, $key, $this->batch));
    }

    private function complete(string $outcome = 'completed'): array
    {
        return $this->inSchool(fn () => app(PolicyDestructiveIntents::class)
            ->complete($this->operation, $this->batch, $outcome, hash('sha256', 'owner completion receipt')));
    }

    private function inSchool(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function inPlatform(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $operation);
    }

    private function peer(): Connection
    {
        return DB::connection('intent_peer');
    }

    private function sql(string $sql, array $bindings = []): void
    {
        $this->peer()->getPdo()->prepare($sql)->execute($bindings);
    }

    private function sqlRefuses(callable $operation, string $state = '55P03'): void
    {
        try {
            $operation();
            self::fail('A protected write succeeded.');
        } catch (PDOException $error) {
            self::assertSame($state, $error->getCode(), $error->getMessage());
        }
    }

    private function refuses(callable $operation, string $message): void
    {
        try {
            $operation();
            self::fail('An invalid retention intent operation succeeded.');
        } catch (LogicException $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }

    private function edge(string $childLevel, string $child, string $parentLevel, string $parent): string
    {
        $id = (string) Str::uuid();
        DB::table('set_scope_ancestry')->insert(['id' => $id, 'child_level' => $childLevel, 'child_id' => $child,
            'parent_level' => $parentLevel, 'parent_id' => $parent, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }
}
