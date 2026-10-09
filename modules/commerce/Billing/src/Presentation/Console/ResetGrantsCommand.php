<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Grants\GrantsEscalationException;
use Billing\Application\Grants\ResetGrants;
use Illuminate\Console\Command;

final class ResetGrantsCommand extends Command
{
    protected $signature = 'billing:grants:reset {--period= : Target period key (YYYY-MM)}';

    protected $description = 'Reset monthly AI credit grants with optional rollover expiry';

    public function handle(ResetGrants|false|null $reset = null): int
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.console.resetgrantscommand');
        $reset = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($reset, \Billing\Application\Grants\ResetGrants::class);
        try {
            $period = $this->option('period');
            $periodKey = is_string($period) && $period !== '' ? $period : null;
            $count = $reset->execute(periodKey: $periodKey);
            $this->components->info("Processed {$count} account grant reset(s).");

            $missing = $reset->detectAccountsWithoutGrant();
            if ($missing !== []) {
                $this->components->warn('Accounts without ai_credits entitlement: '.implode(', ', $missing));
            }

            return self::SUCCESS;
        } catch (GrantsEscalationException $exception) {
            $this->components->error($exception->reason);

            return self::FAILURE;
        }
    }
}
