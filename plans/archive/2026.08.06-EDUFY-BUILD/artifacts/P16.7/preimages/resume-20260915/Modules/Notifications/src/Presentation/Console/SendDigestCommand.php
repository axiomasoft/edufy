<?php

declare(strict_types=1);

namespace Notifications\Presentation\Console;

use DateTimeImmutable;
use Illuminate\Console\Command;
use Notifications\Application\Digest\DigestJob;

final class SendDigestCommand extends Command
{
    protected $signature = 'notifications:send-digest';

    protected $description = 'Собрать и поставить во внутреннюю доставку готовые дайджесты уведомлений.';

    public function handle(DigestJob $job): int
    {
        $this->info("Prepared {$job->run(now: new DateTimeImmutable)} notification digest(es).");

        return self::SUCCESS;
    }
}
