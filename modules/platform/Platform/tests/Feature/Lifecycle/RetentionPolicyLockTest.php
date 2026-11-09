<?php

declare(strict_types=1);

namespace Platform\Tests\Feature\Lifecycle;

use Database\Seeders\SetDefinitionsSeeder;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use LogicException;
use Platform\Application\Lifecycle\ResolveEffectiveRetention;
use Platform\Contracts\SettingsPort;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use RuntimeException;

final class RetentionPolicyLockTest extends ServiceTestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([SetScopeLevelsSeeder::class, SetDefinitionsSeeder::class]);
        config(['database.connections.retention_lock_peer' => config('database.connections.'.DB::getDefaultConnection())]);
        $this->peer()->statement("SET lock_timeout = '100ms'");
        $this->peer()->statement("SET statement_timeout = '3s'");
    }

    protected function tearDown(): void
    {
        $peer = $this->peer();
        while ($peer->transactionLevel() > 0) {
            $peer->rollBack();
        }
        DB::purge('retention_lock_peer');
        parent::tearDown();
    }

    public function test_outer_transaction_is_refused_before_callback(): void
    {
        $called = false;
        DB::beginTransaction();
        try {
            app(ResolveEffectiveRetention::class)->during('ntf.retention_days', function () use (&$called): void {
                $called = true;
            });
            self::fail('An outer transaction reached irreversible work.');
        } catch (LogicException $error) {
            self::assertSame('Retention policy callback must run outside a transaction.', $error->getMessage());
        } finally {
            DB::rollBack();
        }
        self::assertFalse($called);
    }

    public function test_busy_catalog_refuses_immediately_before_callback(): void
    {
        $called = false;
        $this->peer()->beginTransaction();
        $this->peer()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['settings-catalog']);
        // The old blocking acquisition would raise a SQL timeout rather than the explicit busy refusal.
        DB::statement("SET statement_timeout = '250ms'");
        try {
            app(ResolveEffectiveRetention::class)->during('ntf.retention_days', function () use (&$called): void {
                $called = true;
            });
            self::fail('A competing owner writer was ignored.');
        } catch (LogicException $error) {
            self::assertSame('Retention policy lock is busy.', $error->getMessage());
        } finally {
            DB::statement('RESET statement_timeout');
            $this->peer()->rollBack();
        }
        self::assertFalse($called);
        $this->assertExclusiveAvailable('settings-catalog');
    }

    public function test_owner_policy_writer_is_excluded_through_callback_and_succeeds_after_release(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            app(SettingsPort::class)->put('ntf.retention_days', 'platform', null, 90);
            $result = app(ResolveEffectiveRetention::class)->during('ntf.retention_days', function (int $days): string {
                self::assertSame(90, $days);
                self::assertSame(0, DB::transactionLevel(), 'Provider I/O must run after resolution commits.');
                try {
                    $this->asPeer(fn () => app(SettingsPort::class)->put('ntf.retention_days', 'platform', null, 180));
                    self::fail('The owner writer changed policy during deletion.');
                } catch (QueryException $error) {
                    self::assertSame('55P03', $error->errorInfo[0]);
                }
                $this->assertExclusiveUnavailable('settings-catalog');

                return 'finished';
            });
            self::assertSame('finished', $result);
            $this->asPeer(fn () => app(SettingsPort::class)->put('ntf.retention_days', 'platform', null, 180));
            self::assertSame(180, app(ResolveEffectiveRetention::class)->days('ntf.retention_days'));
        });
        $this->assertExclusiveAvailable('settings-catalog');
    }

    public function test_school_floor_ancestry_and_absent_override_stay_locked_until_callback_failure(): void
    {
        $school = (string) Str::uuid();
        $country = (string) Str::uuid();
        app(SettingsPort::class)->registerScope('country', fn (): bool => true);
        DB::table('set_scope_ancestry')->insert([
            'id' => (string) Str::uuid(), 'child_level' => 'school', 'child_id' => $school,
            'parent_level' => 'country', 'parent_id' => $country, 'created_at' => now(), 'updated_at' => now(),
        ]);
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(SettingsPort::class)
            ->put('privacy.att_retention_floor_days', 'country', $country, 900));
        $keys = [
            'settings-catalog', 'settings-policy:privacy.att_retention_floor_days',
            'settings-ancestry:school:'.$school,
            'settings-target:privacy.att_retention_days:platform:platform',
            'settings-target:privacy.att_retention_days:school:'.$school,
            'settings-target:privacy.att_retention_days:country:'.$country,
        ];
        $failure = new RuntimeException('Provider deletion failed.');
        try {
            app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ResolveEffectiveRetention::class)
                ->during('privacy.att_retention_days', function (int $days) use ($keys, $failure): never {
                    self::assertSame(900, $days);
                    self::assertSame(0, DB::transactionLevel());
                    foreach ($keys as $key) {
                        $this->assertExclusiveUnavailable($key);
                    }
                    throw $failure;
                }));
            self::fail('Provider failure was swallowed.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        foreach ($keys as $key) {
            $this->assertExclusiveAvailable($key);
        }
    }

    public function test_ancestry_contention_is_bounded_and_releases_partial_session_locks(): void
    {
        $school = (string) Str::uuid();
        $this->peer()->beginTransaction();
        $this->peer()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['settings-ancestry:school:'.$school]);
        DB::statement("SET lock_timeout = '5s'");
        $called = false;
        $started = microtime(true);
        try {
            app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => app(ResolveEffectiveRetention::class)
                ->during('ntf.retention_days', function () use (&$called): void {
                    $called = true;
                }));
            self::fail('Contended ancestry allowed a policy decision.');
        } catch (QueryException $error) {
            self::assertSame('55P03', $error->errorInfo[0]);
            self::assertStringContainsString('settings-ancestry', $error->getMessage());
            self::assertLessThan(3, microtime(true) - $started, 'Policy resolution inherited an unbounded caller wait.');
            self::assertSame('5s', DB::selectOne('SHOW lock_timeout')->lock_timeout);
        } finally {
            $this->peer()->rollBack();
            DB::statement('RESET lock_timeout');
        }
        self::assertFalse($called);
        self::assertSame(0, DB::transactionLevel());
        $this->assertExclusiveAvailable('settings-catalog');
        $this->assertExclusiveAvailable('settings-policy:ntf.retention_days');
    }

    public function test_read_replica_is_never_used_for_locks_or_authoritative_resolution(): void
    {
        $connection = DB::connection();
        $read = $connection->getReadPdo();
        $connection->setReadPdo(static fn (): never => throw new LogicException('Read replica accessed.'));
        try {
            $result = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(ResolveEffectiveRetention::class)
                ->during('ntf.retention_days', function (int $days): int {
                    self::assertSame(0, DB::transactionLevel());
                    $this->assertExclusiveUnavailable('settings-catalog');

                    return $days;
                }));
            self::assertSame(365, $result);
        } finally {
            $connection->setReadPdo($read);
        }
        $this->assertExclusiveAvailable('settings-catalog');
    }

    public function test_replaced_lock_session_refuses_before_callback_and_releases_original_session(): void
    {
        $connection = DB::connection();
        $replaced = false;
        $called = false;
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use ($connection, &$replaced): void {
            if ($event->connection === $connection && ! $replaced) {
                $replaced = true;
                DB::reconnect();
            }
        });
        try {
            app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(ResolveEffectiveRetention::class)
                ->during('ntf.retention_days', function () use (&$called): void {
                    $called = true;
                }));
            self::fail('A replacement session was treated as the policy lock holder.');
        } catch (LogicException $error) {
            self::assertSame('Retention policy lock session changed.', $error->getMessage());
        }
        self::assertTrue($replaced);
        self::assertFalse($called);
        $this->assertExclusiveAvailable('settings-catalog');
        $this->assertExclusiveAvailable('settings-policy:ntf.retention_days');
        $this->assertExclusiveAvailable('settings-target:ntf.retention_days:platform:platform');
    }

    public function test_lost_lock_is_reported_and_remaining_session_locks_are_released(): void
    {
        try {
            app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(ResolveEffectiveRetention::class)
                ->during('ntf.retention_days', function (): void {
                    $row = DB::selectOne('SELECT pg_advisory_unlock_shared(hashtextextended(?, 0)) AS unlocked',
                        ['settings-target:ntf.retention_days:platform:platform']);
                    self::assertTrue($row->unlocked);
                }));
            self::fail('A lost policy lock was silently accepted.');
        } catch (LogicException $error) {
            self::assertSame('Retention policy lock was lost.', $error->getMessage());
        }
        $this->assertExclusiveAvailable('settings-catalog');
        $this->assertExclusiveAvailable('settings-policy:ntf.retention_days');
        $this->assertExclusiveAvailable('settings-target:ntf.retention_days:platform:platform');
    }

    private function peer(): Connection
    {
        return DB::connection('retention_lock_peer');
    }

    private function asPeer(callable $operation): mixed
    {
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection('retention_lock_peer');
        try {
            return $operation();
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    private function assertExclusiveUnavailable(string $key): void
    {
        $row = $this->peer()->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS locked', [$key]);
        try {
            self::assertFalse($row->locked, $key);
        } finally {
            if ($row->locked) {
                $this->peer()->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
            }
        }
    }

    private function assertExclusiveAvailable(string $key): void
    {
        $row = $this->peer()->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0)) AS locked', [$key]);
        try {
            self::assertTrue($row->locked, $key);
        } finally {
            if ($row->locked) {
                $this->peer()->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
            }
        }
    }
}
