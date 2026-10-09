<?php

declare(strict_types=1);

namespace Notifications\Infrastructure;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Application\Ports\School\TransferNotifier as TransferNotifierPort;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Notifications\Contracts\NotificationBus;

/** Resolve scoped notification dependencies when an edge runs, after provider boot. */
final readonly class TransferNotifier implements TransferNotifierPort
{
    public function __construct(private Container|false|null $container = null) {}

    /**
     * @param  list<string>  $userIds
     * @param  array<string, string>  $payload
     */
    public function notifyRecipients(array $userIds, array $payload, string $schoolId): void
    {
        NotificationsAdmission::require('notifications.delivery.transfer');
        /** @var NotificationBus $bus */
        $bus = NotificationsAdmission::resolve($this->container, \Illuminate\Contracts\Container\Container::class)->make(NotificationBus::class);
        if (! $bus instanceof TransferNotifierPort) {
            throw new LogicException('NotificationBus must support transactional transfer notifications.');
        }
        $bus->notifyRecipients(userIds: $userIds, payload: $payload, schoolId: $schoolId);
    }
}
