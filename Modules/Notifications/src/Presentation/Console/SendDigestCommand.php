<?php

declare(strict_types=1);

namespace Notifications\Presentation\Console;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Illuminate\Console\Command;
use Notifications\Application\Digest\DigestJob;

final class SendDigestCommand extends Command
{
    protected $signature = 'notifications:send-digest';

    protected $description = 'Собрать и поставить во внутреннюю доставку готовые дайджесты уведомлений.';

    public function handle(DigestJob|false|null $job = null): int
    {
        NotificationsAdmission::require('notifications.digest.prepare');
        $this->info("Prepared {NotificationsAdmission::resolve($job, \Notifications\Application\Digest\DigestJob::class)->run(now: now()->toDateTimeImmutable())} notification digest(es).");

        return self::SUCCESS;
    }
}
