<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Compliance\CrossBorderReport;
use Illuminate\Console\Command;
use Platform\Contracts\TenantContext;

final class CrossBorderReportCommand extends Command
{
    protected $signature = 'ai:cross-border:report';

    protected $description = 'Выгрузка реестра иностранных получателей и уведомлений РКН.';

    public function handle(CrossBorderReport $report, TenantContext $tenant): int
    {
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $rows = $tenant->runPlatform(operation: fn (): array => $report->execute());
        $this->line(json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
