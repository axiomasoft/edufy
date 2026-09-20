<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Application\Gate\EscalateExpiredReservations;
use Illuminate\Console\Command;

final class EscalateReservationsCommand extends Command
{
    protected $signature = 'billing:reservations:escalate';

    protected $description = 'Escalate AI credit reservations that expired by TTL';

    public function handle(EscalateExpiredReservations $escalate): int
    {
        $count = $escalate->execute();
        $this->components->info("Escalated {$count} expired reservation(s).");

        return self::SUCCESS;
    }
}
