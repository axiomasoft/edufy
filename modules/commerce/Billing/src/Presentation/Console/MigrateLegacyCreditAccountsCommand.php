<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Infrastructure\Tariffler\Cutover\LegacyCreditBalanceMigrator;
use Billing\Infrastructure\Tariffler\Cutover\ShadowComparison;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class MigrateLegacyCreditAccountsCommand extends Command
{
    protected $signature = 'billing:migrate-legacy-credit-accounts {action : shadow, migrate or rollback} {account?} {--wave= : Wave 1 through 8}';

    protected $description = 'Compare or transfer the selected credit account or cutover wave';

    public function handle(LegacyCreditBalanceMigrator $migrator, ShadowComparison $shadow, TenantContext $tenant): int
    {
        $action = $this->argument('action');
        $account = $this->argument('account');
        $wave = $this->option('wave');
        if (! in_array($action, ['shadow', 'migrate', 'rollback'], true) || (($account === null) === ($wave === null))
            || ($wave !== null && ! preg_match('/^[1-8]$/D', $wave))) {
            return self::INVALID;
        }

        return $tenant->runFor(TenantKey::platform(), function () use ($action, $account, $wave, $migrator, $shadow) {
            $accounts = $account === null ? DB::connection('commerce')->table('bil_credit_accounts')
                ->whereRaw('get_byte(uuid_send(id), 15) % 8 = ?', [(int) $wave - 1])->orderBy('id')->lazyById()->pluck('id') : [$account];
            foreach ($accounts as $id) {
                $result = match ($action) {
                    'shadow' => $shadow->compare($id),
                    'migrate' => $migrator->migrate($id),
                    'rollback' => $migrator->rollback($id),
                };
                $this->line(json_encode(['account' => $id, $action => $result], JSON_THROW_ON_ERROR));
            }

            return self::SUCCESS;
        });
    }
}
