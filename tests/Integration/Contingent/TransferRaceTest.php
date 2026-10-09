<?php

declare(strict_types=1);

namespace Tests\Integration\Contingent;

use Symfony\Component\Process\Process;
use Tests\Support\TestResourceGuard;
use Tests\TestCase;

final class TransferRaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
    }

    public function test_two_real_workers_leave_one_recipient_episode_and_one_opened_event(): void
    {
        $process = new Process([
            PHP_BINARY,
            'modules/school/Contingent/tests/Feature/Transfer/concurrency.php',
        ], base_path());
        $process->setTimeout(60);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
        $lines = array_values(array_filter(explode(PHP_EOL, trim($process->getOutput()))));
        $result = json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(TestResourceGuard::databaseName(), $result['database']);

        foreach (['duplicate_initiation', 'recipient_acceptance'] as $race) {
            $barrierPids = $result[$race]['barrier_connections'];
            $workerPids = array_column($result[$race]['workers'], 'pid');
            $statuses = array_column($result[$race]['workers'], 'status');
            sort($barrierPids);
            sort($workerPids);
            sort($statuses);

            self::assertCount(2, array_unique($barrierPids));
            self::assertCount(2, array_unique($workerPids));
            self::assertSame($barrierPids, $workerPids);
            self::assertSame(['rejected', 'succeeded'], $statuses);
        }

        self::assertSame([
            'active_recipient_episodes' => 1,
            'approved_coordinators' => 1,
            'waiting_coordinators' => 1,
            'opened_events' => 1,
        ], $result['persisted']);

        fwrite(STDOUT, json_encode([
            'race' => 'green',
            'database' => $result['database'],
            'duplicate_initiation_pids' => array_column($result['duplicate_initiation']['workers'], 'pid'),
            'recipient_acceptance_pids' => array_column($result['recipient_acceptance']['workers'], 'pid'),
            'persisted' => $result['persisted'],
        ], JSON_THROW_ON_ERROR).PHP_EOL);
    }
}
