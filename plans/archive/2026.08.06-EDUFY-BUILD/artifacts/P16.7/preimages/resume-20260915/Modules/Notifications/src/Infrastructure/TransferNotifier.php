<?php

declare(strict_types=1);

namespace Notifications\Infrastructure;

use Contingent\Contracts\TransferNotifier as TransferNotifierPort;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Notifications\Contracts\NotificationBus;

/** Resolve scoped notification dependencies when an edge runs, after provider boot. */
final readonly class TransferNotifier implements TransferNotifierPort
{
    public function __construct(private Container $container) {}

    /**
     * @param  list<string>  $userIds
     * @param  array<string, string>  $payload
     */
    public function notifyRecipients(array $userIds, array $payload, string $schoolId): void
    {
        /** @var NotificationBus $bus */
        $bus = $this->container->make(NotificationBus::class);
        if (! $bus instanceof TransferNotifierPort) {
            throw new LogicException('NotificationBus must support transactional transfer notifications.');
        }
        $bus->notifyRecipients(userIds: $userIds, payload: $payload, schoolId: $schoolId);
    }
}
