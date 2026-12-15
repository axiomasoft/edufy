<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Infrastructure\Composition\OwnerAdmission;
use Billing\Infrastructure\Tariffler\EdufyAuthorityVerifier;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tariffler\Quotas\Usage\ReserveUsage;

require_once __DIR__.'/MultiLevelQuotaDelegationAndSpilloverTest.php';

final class TarifflerConcurrencyBarrierS14Test extends ServiceTestCase
{
    public function test_twenty_postgres_sessions_spend_against_the_same_school_and_class_windows(): void
    {
        $f = new DelegationFixture(schoolSpace: true);
        $pool = $f->ministry('1000');
        $school = 'school:'.$f->owner->school;
        $class = 'class:'.Str::uuid7();
        $f->edge($f->root, $school, '600');
        $f->edge($school, $class, '500');
        $f->edge($class, 'student:'.$f->owner->student, '400', cadence: 'daily');
        $f->query = $f->owner->query('school_lesson', 'student', $f->owner->student);
        app(EdufyAuthorityVerifier::class)->verify($f->query, ReserveUsage::ACTION);
        $f->usageCatalog();
        $admin = DB::connection('pgsql');
        self::assertTrue(OwnerAdmission::guardedDatabaseOwner($admin));
        $limit = (int) $admin->scalar("SELECT rolconnlimit FROM pg_roles WHERE rolname='commerce_runtime'");
        $admin->statement('ALTER ROLE commerce_runtime CONNECTION LIMIT 48');
        try {
            $this->runWorkers($f, $pool);
        } finally {
            DB::connection('pgsql')->statement("ALTER ROLE commerce_runtime CONNECTION LIMIT {$limit}");
        }
    }

    private function runWorkers(DelegationFixture $f, string $pool): void
    {
        // No inherited PostgreSQL sockets. The controller opens its lock session after the fork.
        foreach (array_keys(DB::getConnections()) as $name) {
            DB::purge($name);
        }
        $gate = random_int(1, 2147483647);
        $children = [];
        $pipes = [];
        try {
            for ($i = 0; $i < 20; ++$i) {
                [$parent, $worker] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                $pid = pcntl_fork();
                self::assertNotSame(-1, $pid);
                if ($pid === 0) {
                    fclose($parent);
                    foreach ($pipes as $other) {
                        fclose($other);
                    }
                    try {
                        if (fread($worker, 1) !== 'G') {
                            exit(2);
                        }
                        $db = DB::connection();
                        $backend = $db->scalar('SELECT pg_backend_pid()');
                        $timeout = $db->scalar('SHOW lock_timeout');
                        $db->statement("SET lock_timeout = '35s'");
                        $db->selectOne('SELECT pg_advisory_lock_shared(?)', [$gate]);
                        $db->selectOne('SELECT pg_advisory_unlock_shared(?)', [$gate]);
                        $db->selectOne("SELECT set_config('lock_timeout', ?, false)", [$timeout]);
                        [$fact] = $f->spend('20', '15');
                        fwrite($worker, json_encode(['backend' => $backend, 'fact' => $fact->factId])."\n");
                        exit(0);
                    } catch (\Throwable $e) {
                        fwrite($worker, json_encode(['error' => $e->getMessage()])."\n");
                        exit(1);
                    }
                }
                fclose($worker);
                stream_set_timeout($parent, 60);
                $pipes[$pid] = $parent;
                $children[$pid] = true;
            }

            $db = DB::connection();
            $db->selectOne('SELECT pg_advisory_lock(?)', [$gate]);
            try {
                foreach ($pipes as $pipe) {
                    fwrite($pipe, 'G');
                }
                $deadline = hrtime(true) + 30_000_000_000;
                do {
                    $waiting = (int) $db->scalar("SELECT count(DISTINCT pid) FROM pg_locks WHERE locktype='advisory'
                        AND classid=0 AND objid=? AND objsubid=1 AND mode='ShareLock' AND NOT granted", [$gate]);
                    if ($waiting === 20) {
                        break;
                    }
                    usleep(10_000);
                } while (hrtime(true) < $deadline);
                self::assertSame(20, $waiting, 'All workers must be waiting on the same PG lock before release.');
            } finally {
                $db->selectOne('SELECT pg_advisory_unlock(?)', [$gate]);
            }

            $facts = [];
            $backends = [];
            foreach ($pipes as $pid => $pipe) {
                $line = fgets($pipe);
                self::assertIsString($line, 'Worker timed out');
                $result = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                pcntl_waitpid($pid, $status);
                unset($children[$pid]);
                self::assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0, $line);
                $backends[] = $result['backend'];
                $facts[] = $result['fact'];
            }
            self::assertCount(20, array_unique($backends));
            $revisions = DB::table('trf_usage_revisions')->where('space_id', config('tariffler.space_id'))
                ->where('revision', 1)->whereIn('fact_id', $facts);
            self::assertSame(20, $revisions->count());
            $committed = $revisions->selectRaw('sum(quantity)::text AS total')->first()->total;
            self::assertSame('300', $committed);
            self::assertSame('1000', bcadd($committed, $f->remaining($pool), 0));
            $windows = DB::table('trf_binding_windows')->where('pool_id', $pool)->orderByDesc('limit_minor')->get();
            self::assertSame(['600', '500', '400'], $windows->pluck('limit_minor')->all());
            $daily = $windows->last();
            self::assertSame(86400, strtotime($daily->ends_at) - strtotime($daily->starts_at));
            self::assertSame($daily->period_key, (new \DateTimeImmutable($daily->starts_at))
                ->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d'));
            foreach ($windows as $window) {
                self::assertSame('0', $window->held);
                self::assertSame($committed, $window->used);
                self::assertGreaterThanOrEqual(0, bccomp($window->limit_minor, $window->used, 0));
            }
        } finally {
            foreach (array_keys($children) as $pid) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
        }
    }
}
