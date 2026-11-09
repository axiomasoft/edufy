<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Application\Reconciliation\ReconcileCreditBijection;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class ReconcileCreditsCommand extends Command
{
    protected $signature = 'ai:reconcile:credits {accountId} {--school=}';

    protected $description = 'Audit legacy credit discrepancies for an operator; never repair money.';

    public function handle(ReconcileCreditBijection|false|null $reconciler = null, TenantContext|false|null $tenant = null): int
    {
        OwnerAdmission::require('ai.console.reconcilecreditscommand');
        $reconciler = OwnerAdmission::resolve($reconciler, ReconcileCreditBijection::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        if (! $tenant->isPlatform()) {
            $this->error('Команда требует platform-контекст.');

            return self::FAILURE;
        }

        $school = $this->option('school');
        $account = (string) $this->argument('accountId');
        if (! is_string($school) || ! Str::isUuid($school) || ! Str::isUuid($account)) {
            $this->error('Укажите UUID счёта и --school: аудит только для явно заданной школы, без автоматического ремонта.');

            return self::FAILURE;
        }
        $result = $tenant->runFor(new TenantKey('school', $school),
            operation: fn (): array => $reconciler->execute(accountId: $account),
        );
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
