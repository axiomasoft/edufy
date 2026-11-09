<?php

declare(strict_types=1);

namespace Notifications\Presentation\Console;

use Illuminate\Console\Command;
use Notifications\Application\Crisis\DeliverCrisisInbox;

final class DeliverCrisisInboxCommand extends Command
{
    protected $signature = 'notifications:deliver-crisis-inbox {--limit=20}';

    protected $description = 'Commit mandatory parent inbox effects and their owner receipts from saved scoped crisis intents.';

    public function handle(DeliverCrisisInbox $delivery): int
    {
        $result = $delivery->execute(limit: (int) $this->option('limit'));
        $this->line('Delivered '.$result['delivered'].'; unresolved '.$result['unresolved'].'.');

        return $result['unresolved'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
