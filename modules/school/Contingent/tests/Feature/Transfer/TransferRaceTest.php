<?php

declare(strict_types=1);

namespace Contingent\Tests\Feature\Transfer;

use Edufy\Testing\TestResourceGuard;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** C1.1: moved from tests/Integration/Contingent; two real workers race on the committed school schema. */
final class TransferRaceTest extends TestCase
{
    use DatabaseMigrations;

    public function test_two_real_workers_leave_one_recipient_episode_and_one_opened_event(): void
    {
        $process = new Process([PHP_BINARY, __DIR__.'/concurrency.php'], dirname(base_path(), 2));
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
    }
}
