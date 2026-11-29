<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Maintenance\EnsureTaskPartitions;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class EnsureAiPartitionsCommand extends Command
{
    protected $signature = 'ai:ensure-partitions {--finalize-pending : Finish interrupted detaches and print the number finalized}';

    protected $description = 'Create weekly ai_task_payloads partitions on the maintenance horizon';

    public function handle(EnsureTaskPartitions|false|null $maintenance = null): int
    {
        OwnerAdmission::require('ai.console.ensureaipartitionscommand');
        $maintenance = OwnerAdmission::resolve($maintenance, EnsureTaskPartitions::class);
        $count = app(TenantContext::class)->runFor(TenantKey::platform(), fn (): int => $this->option('finalize-pending')
            ? $maintenance->recoverPendingDetaches()
            : $maintenance->execute());
        $this->line((string) $count);

        return self::SUCCESS;
    }
}
