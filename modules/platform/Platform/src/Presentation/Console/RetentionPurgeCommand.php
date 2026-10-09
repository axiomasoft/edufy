<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Platform\Application\Lifecycle\RunRetentionPurge;
use Platform\Infrastructure\Composition\OwnerAdmission;

final class RetentionPurgeCommand extends Command
{
    protected $signature = 'retention:purge {--contour= : att_files, notifications or audit_log}';

    protected $description = 'Очистить истёкшие данные по реестру retention';

    public function handle(RunRetentionPurge|false|null $runner = null): int
    {
        OwnerAdmission::require('platform.console.retentionpurgecommand');
        $runner = OwnerAdmission::resolve($runner, RunRetentionPurge::class);
        $this->line(json_encode($runner->execute(contour: $this->option('contour')), JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
