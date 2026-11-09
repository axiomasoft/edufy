<?php

declare(strict_types=1);

namespace Notifications\Application\Delivery;

/** Sandbox boundary for an external channel. Implementations must not open a network connection. */
interface ExternalDeliveryProvider
{
    /** @return 'accepted'|'rejected'|'timeout_before_accept'|'timeout_after_accept' */
    public function submit(string $idempotencyKey, string $canonicalAccountId): string;

    /** @return 'accepted'|'rejected'|'absent'|'unknown' */
    public function status(string $idempotencyKey): string;
}
