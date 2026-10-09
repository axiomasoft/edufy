<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Reconciliation\CreditSpendReport;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Edufy\Kernel\Tenancy\TenantContext;

final class CreditSpendReportCommand extends Command
{
    protected $signature = 'ai:credits:spend-report {accountId} {--from=} {--to=}';

    protected $description = 'Report where credits were spent for an account over a period.';

    public function handle(CreditSpendReport|false|null $report = null, TenantContext|false|null $tenant = null): int
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.console.creditspendreportcommand');
        $report = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($report, \AiCore\Application\Reconciliation\CreditSpendReport::class);
        $tenant = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($tenant, \Edufy\Kernel\Tenancy\TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $from = $this->option('from') !== null
            ? new DateTimeImmutable((string) $this->option('from'))
            : now()->startOfMonth()->toDateTimeImmutable();
        $to = $this->option('to') !== null
            ? new DateTimeImmutable((string) $this->option('to'))
            : now()->toDateTimeImmutable();

        $result = $tenant->runPlatform(
            operation: fn (): array => $report->execute(
                accountId: (string) $this->argument('accountId'),
                from: $from,
                to: $to,
            ),
        );

        $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
