<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Application\Maintenance\PartitionMaintenance;
use Mockery;

/** Run the real partition creation SQL in the fixture owner's run-local database. */
final class TaskPartitionFixture
{
    public static function maintenance(): EnsureTaskPartitions
    {
        $maintenance = Mockery::mock(PartitionMaintenance::class);
        $maintenance->shouldReceive('withMaintenanceLock')->andReturnUsing(static fn (callable $create) => $create());

        return new EnsureTaskPartitions($maintenance);
    }
}
