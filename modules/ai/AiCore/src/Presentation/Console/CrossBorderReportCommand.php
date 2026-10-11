<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Compliance\CrossBorderReport;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class CrossBorderReportCommand extends Command
{
    protected $signature = 'ai:cross-border:report';

    protected $description = 'Выгрузка реестра иностранных получателей и уведомлений РКН.';

    public function handle(CrossBorderReport|false|null $report = null, TenantContext|false|null $tenant = null): int
    {
        OwnerAdmission::require('ai.console.crossborderreportcommand');
        $report = OwnerAdmission::resolve($report, CrossBorderReport::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $rows = $tenant->runFor(TenantKey::platform(), operation: fn (): array => $report->execute());
        $this->line(json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
