<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Gate\EscalateExpiredReservations;
use Illuminate\Console\Command;

final class EscalateReservationsCommand extends Command
{
    protected $signature = 'billing:reservations:escalate';

    protected $description = 'Escalate AI credit reservations that expired by TTL';

    public function handle(EscalateExpiredReservations|false|null $escalate = null): int
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.console.escalatereservationscommand');
        $escalate = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($escalate, \Billing\Application\Gate\EscalateExpiredReservations::class);
        $count = $escalate->execute();
        $this->components->info("Escalated {$count} expired reservation(s).");

        return self::SUCCESS;
    }
}
