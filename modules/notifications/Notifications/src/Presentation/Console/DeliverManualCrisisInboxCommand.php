<?php

declare(strict_types=1);

namespace Notifications\Presentation\Console;

use Illuminate\Console\Command;
use Notifications\Application\Crisis\DeliverManualCrisisInbox;

final class DeliverManualCrisisInboxCommand extends Command
{
    protected $signature = 'notifications:deliver-manual-crisis-inbox {--limit=20}';

    protected $description = 'Commit mandatory moderation staff inboxes from retained scoped signals.';

    public function handle(DeliverManualCrisisInbox $delivery): int
    {
        $result = $delivery->execute((int) $this->option('limit'));
        $this->line('Delivered '.$result['delivered'].'; unresolved '.$result['unresolved'].'.');

        return $result['unresolved'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
