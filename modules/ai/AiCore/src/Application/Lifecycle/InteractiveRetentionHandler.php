<?php

declare(strict_types=1);

namespace AiCore\Application\Lifecycle;

use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use AiCore\Infrastructure\Lifecycle\AiSessionRetentionPolicy;
use AiCore\Infrastructure\Lifecycle\AiVlmResultRetentionPolicy;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;

final class InteractiveRetentionHandler
{
    public static function register(\Edufy\Kernel\Lifecycle\LifecycleRegistrar $registry): void
    {
        $registry->register(model: AiSession::class, policy: AiSessionRetentionPolicy::class);
        $registry->register(model: AiVlmResult::class, policy: AiVlmResultRetentionPolicy::class);
    }
}
