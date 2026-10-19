<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Reconciliation\CreditSpendReport;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class CreditSpendReportCommand extends Command
{
    protected $signature = 'ai:credits:spend-report {accountId} {--school=} {--from=} {--to=}';

    protected $description = 'Report where credits were spent for an account over a period.';

    public function handle(CreditSpendReport|false|null $report = null, TenantContext|false|null $tenant = null): int
    {
        OwnerAdmission::require('ai.console.creditspendreportcommand');
        $report = OwnerAdmission::resolve($report, CreditSpendReport::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }
        $school = $this->option('school');
        if (! is_string($school) || ! Str::isUuid($school)) {
            $this->error('Укажите --school с UUID школы: Commerce проверяет текущую связь школы и счёта.');

            return self::FAILURE;
        }

        $from = $this->option('from') !== null
            ? new DateTimeImmutable((string) $this->option('from'))
            : now()->startOfMonth()->toDateTimeImmutable();
        $to = $this->option('to') !== null
            ? new DateTimeImmutable((string) $this->option('to'))
            : now()->toDateTimeImmutable();

        $result = $tenant->runFor(new TenantKey('school', $school),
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
