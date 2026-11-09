<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Settings;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Platform\Application\Settings\SettingsResolver;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetDefinition;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

final class SnapshotCoherenceTest extends ServiceTestCase
{
    use DatabaseMigrations;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->seed(SetScopeLevelsSeeder::class);
        $this->key = SetDefinition::factory()->create(['category' => 'platform', 'value_type' => 'int',
            'default_value' => 200, 'scope_levels' => [], 'constraints' => ['min' => 1],
            'value_schema' => ['type' => 'integer'], 'minimum_key' => null])->key;
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SettingsResolver::class)
            ->put(key: $this->key, level: 'platform', scopeId: null, value: 300));
    }

    public static function callerTransactions(): array
    {
        return ['top level' => [null], 'nested repeatable read' => ['REPEATABLE READ'], 'nested serializable' => ['SERIALIZABLE']];
    }

    #[DataProvider('callerTransactions')]
    public function test_nonempty_values_and_version_share_one_view_when_a_second_connection_commits_between_reads(?string $callerIsolation): void
    {
        $connection = DB::connection();
        config(['database.connections.snapshot_peer' => $connection->getConfig()]);
        $peer = DB::connection('snapshot_peer');
        $dispatcher = $connection->getEventDispatcher();
        $scopedDispatcher = clone $dispatcher;
        $connection->setEventDispatcher($scopedDispatcher);
        $committedVersion = null;
        try {
            app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($connection, $peer, $scopedDispatcher, $callerIsolation, &$committedVersion): void {
                self::assertNotSame((int) $connection->selectOne('SELECT pg_backend_pid() AS pid')->pid,
                    (int) $peer->selectOne('SELECT pg_backend_pid() AS pid')->pid);
                // Prime the normal repository cache. The direct peer write below leaves it at 300; snapshots
                // must read their RR view instead, including the final view that sees the committed 400.
                self::assertSame(300, app(SettingsResolver::class)->resolve($this->key));
                $start = app(SettingsResolver::class)->snapshot([$this->key]);
                self::assertSame(300, $start['values'][$this->key]);
                if ($callerIsolation !== null) {
                    $connection->beginTransaction();
                    $connection->statement('SET TRANSACTION ISOLATION LEVEL '.$callerIsolation);
                    // The caller has already read data: snapshot must reuse this established view.
                    self::assertSame($start['version'], (int) $connection->table('set_values')->where('definition_key', $this->key)
                        ->whereNull('scope_type')->whereNull('scope_id')->value('change_seq'));
                }
                $scopedDispatcher->listen(QueryExecuted::class, function (QueryExecuted $query) use ($connection, $peer, $callerIsolation, &$committedVersion): void {
                    if ($committedVersion !== null || ! str_contains($query->sql, 'from "set_values"')
                        || str_contains($query->sql, 'max(') || ! in_array($this->key, $query->bindings, true)) {
                        return;
                    }
                    // A deterministic barrier after the effective value read and before version reads. The owner
                    // SQL write exercises the real change_seq trigger independently of advisory reader locks.
                    self::assertSame(strtolower($callerIsolation ?? 'REPEATABLE READ'),
                        $connection->selectOne('SHOW transaction_isolation')->transaction_isolation);
                    if ($callerIsolation === null) {
                        self::assertSame('on', $connection->selectOne('SHOW transaction_read_only')->transaction_read_only);
                    }
                    $committedVersion = -1;
                    $committedVersion = $peer->transaction(function () use ($peer): int {
                        self::assertSame(1, $peer->table('set_values')->where('definition_key', $this->key)
                            ->whereNull('scope_type')->whereNull('scope_id')->update(['value' => '400']));

                        return (int) $peer->table('set_values')->where('definition_key', $this->key)
                            ->whereNull('scope_type')->whereNull('scope_id')->value('change_seq');
                    });
                });
                $snapshot = app(SettingsResolver::class)->snapshot([$this->key]);
                self::assertNotNull($committedVersion, 'the interleaving barrier was not reached');
                self::assertGreaterThan($start['version'], $committedVersion);
                self::assertSame($start['values'], $snapshot['values']);
                self::assertSame($start['version'], $snapshot['version']);
                if ($callerIsolation !== null) {
                    self::assertSame(1, $connection->transactionLevel());
                    $connection->commit();
                }
                $after = app(SettingsResolver::class)->snapshot([$this->key]);
                self::assertSame(400, $after['values'][$this->key]);
                self::assertSame($committedVersion, $after['version']);
            });
        } finally {
            $connection->setEventDispatcher($dispatcher);
            $connection->rollBack(0);
            DB::purge('snapshot_peer');
        }
    }

    public function test_read_committed_caller_is_rejected_before_any_settings_read_and_keeps_its_transaction(): void
    {
        DB::beginTransaction();
        DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        DB::selectOne('SELECT 1');
        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            try {
                app(TenantContext::class)->runFor(TenantKey::platform(), fn (): array => app(SettingsResolver::class)->snapshot([$this->key]));
                self::fail('READ COMMITTED snapshot was allowed');
            } catch (LogicException $exception) {
                self::assertSame('Settings snapshots require REPEATABLE READ or SERIALIZABLE; read the snapshot before starting a READ COMMITTED transaction.', $exception->getMessage());
            }
            self::assertSame(1, DB::transactionLevel());
            self::assertSame(['SHOW transaction_isolation'], array_column(DB::getQueryLog(), 'query'));
            self::assertSame(1, (int) DB::selectOne('SELECT 1 AS result')->result);
        } finally {
            DB::disableQueryLog();
            DB::rollBack();
        }
    }

    public static function settingsWriters(): array
    {
        return ['owner put' => ['owner'], 'owner forget' => ['forget'],
            'direct value SQL' => ['value'], 'direct definition SQL' => ['definition']];
    }

    #[DataProvider('settingsWriters')]
    public function test_independent_keys_cannot_commit_in_reverse_sequence_order(string $mode): void
    {
        $otherKey = SetDefinition::factory()->create(['category' => 'platform', 'value_type' => 'int',
            'default_value' => 200, 'scope_levels' => [], 'constraints' => ['min' => 1],
            'value_schema' => ['type' => 'integer'], 'minimum_key' => null])->key;
        $tenant = app(TenantContext::class);
        $settings = app(SettingsResolver::class);
        $tenant->runFor(TenantKey::platform(), fn () => $settings->put(key: $otherKey, level: 'platform', scopeId: null, value: 300));
        if ($mode === 'definition') {
            $tenant->runFor(TenantKey::platform(), function () use ($settings, $otherKey): void {
                $settings->forget(key: $this->key, level: 'platform', scopeId: null);
                $settings->forget(key: $otherKey, level: 'platform', scopeId: null);
            });
        }
        $snapshot = fn (): array => $tenant->runFor(TenantKey::platform(), fn (): array => $settings->snapshot([$this->key, $otherKey]));
        $before = $snapshot();
        [$first, $releaseFirst] = $this->writer($mode, $this->key, immediate: false);
        $second = null;
        $releaseSecond = null;
        try {
            $firstAttempt = $this->writerState($first, 'attempt');
            $firstWrite = $this->writerState($first, 'written');
            self::assertGreaterThan($before['version'], $firstWrite['version']);
            $allocated = (int) DB::selectOne('SELECT last_value FROM set_change_seq')->last_value;
            // The second worker requests an immediate commit while the first outer transaction remains held.
            [$second, $releaseSecond] = $this->writer($mode, $otherKey, immediate: true);
            $secondAttempt = $this->writerState($second, 'attempt');
            self::assertNotSame($firstAttempt['pid'], $secondAttempt['pid']);
            $this->awaitCatalogWriterLock($secondAttempt['pid'], $second);
            self::assertStringNotContainsString('"state":"written"', $second->getOutput());
            self::assertSame($allocated, (int) DB::selectOne('SELECT last_value FROM set_change_seq')->last_value,
                'the blocked writer allocated a sequence before obtaining the catalog lock');
            // A snapshot is a pure RR read and must remain available while both writers are outstanding.
            self::assertSame($before, $snapshot());
            $releaseFirst->write("commit\n");
            $releaseFirst->close();
            self::assertSame(0, $first->wait(), $first->getOutput()."\n".$first->getErrorOutput());
            self::assertSame(0, $second->wait(), $second->getOutput()."\n".$second->getErrorOutput());
            $secondWrite = $this->writerState($second, 'written');
            self::assertGreaterThan($firstWrite['version'], $secondWrite['version']);
            $after = $snapshot();
            $value = $mode === 'forget' ? 200 : 400;
            self::assertSame([$this->key => $value, $otherKey => $value], $after['values']);
            self::assertSame($secondWrite['version'], $after['version']);
            self::assertGreaterThan($before['version'], $after['version']);
            // After both commits, another change of the first independent key must raise the max again.
            $tenant->runFor(TenantKey::platform(), fn () => $settings->put(key: $this->key, level: 'platform', scopeId: null, value: 500));
            $latest = $snapshot();
            self::assertSame([$this->key => 500, $otherKey => $value], $latest['values']);
            self::assertGreaterThan($after['version'], $latest['version']);
        } finally {
            $releaseFirst->close();
            $releaseSecond?->close();
            $first->stop();
            $second?->stop();
        }
    }

    /** @return array{Process, InputStream} */
    private function writer(string $mode, string $key, bool $immediate): array
    {
        $input = new InputStream;
        $process = new Process([PHP_BINARY, __DIR__.'/Fixtures/snapshot-writer.php', $mode, $key, '400',
            $immediate ? 'immediate' : 'hold'], base_path(), input: $input, timeout: 20);
        $process->start();

        return [$process, $input];
    }

    /** @return array<string, mixed> */
    private function writerState(Process $process, string $state): array
    {
        $output = $process->getOutput();
        $find = static function () use (&$output, $state): ?array {
            foreach (explode("\n", $output) as $line) {
                $report = json_decode($line, true);
                if (is_array($report) && in_array($report['state'] ?? null, [$state, 'failed'], true)) {
                    return $report;
                }
            }

            return null;
        };
        if ($find() === null && $process->isRunning()) {
            $process->waitUntil(static function (string $type, string $chunk) use (&$output, $find): bool {
                if ($type === Process::OUT) {
                    $output .= $chunk;
                }

                return $find() !== null;
            });
        }
        $report = $find();
        self::assertNotNull($report, 'Missing writer state '.$state."\n".$output."\n".$process->getErrorOutput());
        self::assertSame($state, $report['state'], 'Writer failed before '.$state."\n".$output."\n".$process->getErrorOutput());

        return $report;
    }

    private function awaitCatalogWriterLock(int $pid, Process $process): void
    {
        $deadline = microtime(true) + 8;
        do {
            $waiting = DB::selectOne(<<<'SQL'
SELECT EXISTS (SELECT 1 FROM pg_locks
    WHERE pid = ? AND locktype = 'advisory' AND NOT granted AND objsubid = 1
      AND classid = ((hashtextextended('settings-catalog', 0) >> 32) & 4294967295)::oid
      AND objid = (hashtextextended('settings-catalog', 0) & 4294967295)::oid) AS waiting
SQL, [$pid]);
            if ($waiting->waiting) {
                return;
            }
            self::assertTrue($process->isRunning(), "Writer exited before the lock barrier\n".$process->getOutput()."\n".$process->getErrorOutput());
            usleep(1000);
        } while (microtime(true) < $deadline);
        self::fail('The second writer did not wait for the first transaction catalog lock.');
    }
}
