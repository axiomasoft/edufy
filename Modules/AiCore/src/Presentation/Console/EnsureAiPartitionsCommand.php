<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use Illuminate\Console\Command;

final class EnsureAiPartitionsCommand extends Command
{
    protected $signature = 'ai:ensure-partitions';

    protected $description = 'Create weekly ai_task_payloads partitions on the maintenance horizon';

    public function handle(EnsureTaskPartitions $maintenance): int
    {
        $created = $maintenance->execute();
        $this->line((string) $created);

        return self::SUCCESS;
    }
}
