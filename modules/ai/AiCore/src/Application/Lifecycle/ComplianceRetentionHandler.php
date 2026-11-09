<?php

declare(strict_types=1);

namespace AiCore\Application\Lifecycle;

use AiCore\Domain\Compliance\Models\AiCrossBorderNotification;
use AiCore\Domain\Compliance\Models\AiCrossBorderRecipient;
use AiCore\Infrastructure\Lifecycle\CrossBorderNotificationRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\CrossBorderRecipientRetentionPolicy;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;

final class ComplianceRetentionHandler
{
    public static function register(LifecycleRegistrar $registry): void
    {
        $registry->register(model: AiCrossBorderRecipient::class, policy: CrossBorderRecipientRetentionPolicy::class);
        $registry->register(model: AiCrossBorderNotification::class, policy: CrossBorderNotificationRetentionPolicy::class);
    }
}
