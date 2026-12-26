<?php

declare(strict_types=1);

namespace Notifications\Application;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use InvalidArgumentException;
use Notifications\Application\Ports\Platform\SettingsPort;

final readonly class ResolveCrisisRecipients
{
    public function __construct(private SettingsPort|false|null $settings = null) {}

    /** @return list<string> */
    public function resolve(): array
    {
        RuntimeOwnerAdmission::requireFor('notifications.settings.crisis', 'notifications');
        $roles = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: 'ntf.crisis_recipient_roles');

        if (! is_array($roles) || $roles === [] || ! array_is_list($roles) || ! array_all($roles, fn (mixed $role): bool => is_string($role))) {
            throw new InvalidArgumentException('ntf.crisis_recipient_roles должен содержать непустой список ролей.');
        }

        /** @var list<string> $roles */
        return array_values(array_unique($roles));
    }
}
