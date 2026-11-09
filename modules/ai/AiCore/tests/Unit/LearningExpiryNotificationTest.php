<?php

declare(strict_types=1);

use AiCore\Infrastructure\Unavailable\Domain\UnavailableLearningExpiryProducer;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed on default UnavailableLearningExpiryProducer adapter for LD9', function (): void {
    $adapter = new UnavailableLearningExpiryProducer;

    expect(fn () => $adapter->settleTaskReservationOnExpiry('task-1', 'release'))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => $adapter->submitExpiryNotificationIntent('key-1', 's1', 1, ['s1'], 1))
        ->toThrow(CapabilityUnavailable::class);
    expect(fn () => $adapter->queryExpiryNotificationStatus('key-1'))
        ->toThrow(CapabilityUnavailable::class);
});
