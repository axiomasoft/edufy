<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Platform\Application\Lifecycle\RunRetentionPurge;
use Platform\Infrastructure\Composition\OwnerAdmission;
use Platform\Infrastructure\Lifecycle\SchedulerLease;

final class RetentionPurgeCommand extends Command
{
    protected $signature = 'retention:purge {--contour= : platform audit_log only}';

    protected $description = 'Очистить истёкшие данные по реестру retention';

    public function handle(RunRetentionPurge|false|null $runner = null, SchedulerLease|false|null $lease = null): int
    {
        OwnerAdmission::require('platform.console.retentionpurgecommand');
        $lease = OwnerAdmission::resolve($lease, SchedulerLease::class);
        if (! $lease->tryAcquire('retention-purge')) {
            $this->line('blocked');

            return self::FAILURE;
        }
        try {
            $runner = OwnerAdmission::resolve($runner, RunRetentionPurge::class);
            $contour = $this->option('contour');
            $this->line(json_encode($runner->execute(contour: is_string($contour) && $contour !== '' ? $contour : null), JSON_THROW_ON_ERROR));
        } finally {
            $lease->release('retention-purge');
        }

        return self::SUCCESS;
    }
}
