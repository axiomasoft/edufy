<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Console\Command;

final class EnsureAiPartitionsCommand extends Command
{
    protected $signature = 'ai:ensure-partitions';

    protected $description = 'Create weekly ai_task_payloads partitions on the maintenance horizon';

    public function handle(EnsureTaskPartitions|false|null $maintenance = null): int
    {
        OwnerAdmission::require('ai.console.ensureaipartitionscommand');
        $maintenance = OwnerAdmission::resolve($maintenance, EnsureTaskPartitions::class);
        $created = $maintenance->execute();
        $this->line((string) $created);

        return self::SUCCESS;
    }
}
