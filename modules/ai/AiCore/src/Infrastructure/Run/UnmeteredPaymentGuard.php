<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Run;

use AiCore\Contracts\Run\PaymentGuardPort;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Domain\Models\AiTask;

final readonly class UnmeteredPaymentGuard implements PaymentGuardPort
{
    public function assertAdmittedForPublication(AiTask $task, ?AiRunIntent $intent): void
    {
        if (($task->getAttributes()['pricing_decision'] ?? null) !== 'free' || $intent !== null) {
            throw new \DomainException('PAID_PROFILE_NOT_ENABLED');
        }
    }
}
