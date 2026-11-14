<?php

declare(strict_types=1);

namespace Notifications\Presentation\Console;

use Illuminate\Console\Command;
use Notifications\Application\Digest\DigestJob;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

final class SendDigestCommand extends Command
{
    protected $signature = 'notifications:send-digest';

    protected $description = 'Собрать и поставить во внутреннюю доставку готовые дайджесты уведомлений.';

    public function handle(DigestJob|false|null $job = null): int
    {
        NotificationsAdmission::require('notifications.digest.prepare');
        $count = NotificationsAdmission::resolve($job, DigestJob::class)->run(now: now()->toDateTimeImmutable());
        $this->info("Prepared {$count} notification digest(es).");

        return self::SUCCESS;
    }
}
