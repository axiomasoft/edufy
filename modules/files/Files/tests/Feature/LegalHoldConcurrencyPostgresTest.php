<?php

declare(strict_types=1);

namespace Files\Tests\Feature;

use DateTimeImmutable;
use Files\Infrastructure\Composition\FilesRunDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Vaulter\Drive\Exceptions\Nodes\NodeDeletionBlockedException;

require_once __DIR__.'/VaulterDriveProfilesAndLegalHoldTest.php';

final class LegalHoldConcurrencyPostgresTest extends VaulterDrivePostgresCase
{
    public static function holdFirstCases(): iterable
    {
        yield 'trash with ancestor hold' => ['trash_node', 'subtree'];
        yield 'purge with file hold' => ['purge_node', 'file'];
        yield 'drive delete with drive hold' => ['delete_drive', 'drive'];
        yield 'drive finish with drive hold' => ['purge_drive_finish', 'drive'];
        yield 'revision delete with revision hold' => ['delete_file_revision', 'revision'];
    }

    #[DataProvider('holdFirstCases')]
    public function test_delete_waits_for_a_committed_hold(string $deletion, string $kind): void
    {
        $fixture = $this->fixture();
        $operation = (string) Str::uuid7();
        $worker = null;
        try {
            $this->within(function () use ($fixture, $deletion, $kind, $operation, &$worker): void {
                self::holdTarget($fixture, $kind, $operation, new DateTimeImmutable('2032-01-01T00:00:00Z'));
                if ($deletion === 'purge_drive_finish') {
                    DB::table('v_drives')->where('id', $fixture['drive'])->update(['status' => 'deleting']);
                }
                $worker = $this->startContender($fixture, $deletion, $kind, $operation);
                $this->assertWaitingForCurrentConnection($worker);
            });
            self::assertSame(423, $this->workerStatus($worker));
            $this->within(function () use ($fixture): void {
                self::assertTrue(DB::table('v_file_revisions')->where('id', $fixture['revision'])->exists());
                self::assertTrue(DB::table('v_blobs')->where('id', $fixture['blob'])->exists());
                self::assertNull(DB::table('v_nodes')->where('id', $fixture['node'])->value('trashed_at'));
            });
        } finally {
            $worker?->stop(0);
        }
    }

    public static function deleteFirstCases(): iterable
    {
        yield 'trash then hold the node' => ['trash_node', 'node'];
        yield 'purge then hold the file' => ['purge_node', 'file'];
        yield 'delete then hold the drive' => ['delete_drive', 'drive'];
        yield 'delete then hold the revision' => ['delete_file_revision', 'revision'];
    }

    #[DataProvider('deleteFirstCases')]
    public function test_hold_waits_for_delete_and_cannot_attach_to_a_dead_target(string $deletion, string $kind): void
    {
        $fixture = $this->fixture();
        $operation = (string) Str::uuid7();
        $worker = null;
        try {
            // The after-commit dispatch acquires a tenant-scoped unique job lock.
            $selection = Selection::tenant(new IsolationIdentity('school', self::SCHOOL), new ProfileRef('laravel-scoped', 1));
            app(TenantRuntime::class)->run($selection, new Purpose('files:test'), function () use ($fixture, $deletion, $kind, $operation, &$worker): void {
                $this->within(function () use ($fixture, $deletion, $kind, $operation, &$worker): void {
                    self::deleteTarget($fixture, $deletion);
                    $worker = $this->startContender($fixture, 'hold', $kind, $operation);
                    $this->assertWaitingForCurrentConnection($worker);
                });
            });
            self::assertSame($deletion === 'delete_drive' ? 409 : 404, $this->workerStatus($worker));
            $this->within(fn () => self::assertFalse(DB::table('att_legal_holds')->where('operation_id', $operation)->exists()));
        } finally {
            $worker?->stop(0);
        }
    }

    private function startContender(array $fixture, string $action, string $kind, string $operation): Process
    {
        // A fresh PHP process gets its own PDO session on the same run-owned database.
        $code = <<<'PHP_WORKER'
            require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
            require dirname($argv[1]).'/../Support/FixedActor.php';
            require $argv[1];
            $test = new \Files\Tests\Feature\LegalHoldConcurrencyPostgresTest('test_delete_waits_for_a_committed_hold');
            $test->createApplication();
            $test->contend(json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR), $argv[3], $argv[4], $argv[5]);
            PHP_WORKER;
        $process = new Process([PHP_BINARY, '-r', $code, __FILE__, json_encode($fixture, JSON_THROW_ON_ERROR), $action, $kind, $operation], timeout: 25);
        $process->start();

        return $process;
    }

    public function contend(array $fixture, string $action, string $kind, string $operation): void
    {
        if (! FilesRunDatabase::admits(DB::connection())) {
            throw new \LogicException('Concurrency fixtures require the same marked run-owned database.');
        }

        try {
            $this->within(function () use ($fixture, $action, $kind, $operation): void {
                DB::statement("SET LOCAL statement_timeout = '12s'");
                printf("backend=%d\n", DB::scalar('SELECT pg_backend_pid()'));
                fflush(STDOUT);
                if ($action === 'hold') {
                    self::holdTarget($fixture, $kind, $operation);
                } else {
                    self::deleteTarget($fixture, $action);
                }
            });
            $status = 200;
        } catch (NodeDeletionBlockedException $error) {
            $status = $error->httpStatus();
        } catch (HttpExceptionInterface $error) {
            $status = $error->getStatusCode();
        }
        printf("status=%d\n", $status);
    }

    private function assertWaitingForCurrentConnection(Process $worker): void
    {
        $holder = DB::scalar('SELECT pg_backend_pid()');
        $deadline = hrtime(true) + 8_000_000_000;
        do {
            if (preg_match('/backend=(\d+)/', $worker->getOutput(), $match) === 1
                && DB::scalar('SELECT CAST(? AS integer) = ANY(pg_blocking_pids(CAST(? AS integer)))', [$holder, $match[1]])) {
                self::assertNotSame((int) $holder, (int) $match[1]);

                return;
            }
            usleep(20_000);
        } while ($worker->isRunning() && hrtime(true) < $deadline);

        self::fail('The second connection did not wait for the first: '.$worker->getErrorOutput().$worker->getOutput());
    }

    private function workerStatus(Process $worker): int
    {
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        self::assertSame(1, preg_match('/status=(\d+)/', $worker->getOutput(), $match));

        return (int) $match[1];
    }
}
