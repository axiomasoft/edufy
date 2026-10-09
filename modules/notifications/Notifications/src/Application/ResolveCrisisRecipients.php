<?php

declare(strict_types=1);

namespace Notifications\Application;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use InvalidArgumentException;
use Notifications\Application\Ports\Platform\SettingsPort;

final readonly class ResolveCrisisRecipients
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    /** @return list<string> */
    public function resolve(): array
    {
        NotificationsAdmission::require('notifications.settings.crisis');
        $roles = NotificationsAdmission::resolve($this->settings, \Notifications\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'ntf.crisis_recipient_roles');

        if (! is_array($roles) || $roles === [] || ! array_is_list($roles) || ! array_all($roles, fn (mixed $role): bool => is_string($role))) {
            throw new InvalidArgumentException('ntf.crisis_recipient_roles должен содержать непустой список ролей.');
        }

        /** @var list<string> $roles */
        return array_values(array_unique($roles));
    }
}
