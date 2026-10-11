<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Delivery;

use Notifications\Application\Delivery\ExternalDeliveryProvider;

/** No socket and no delivery to a person. A real provider is outside this iteration. */
final class SandboxExternalDeliveryProvider implements ExternalDeliveryProvider
{
    public function submit(string $idempotencyKey, string $canonicalAccountId): string
    {
        return 'rejected';
    }

    public function status(string $idempotencyKey): string
    {
        return 'unknown';
    }
}
