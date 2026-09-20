<?php

declare(strict_types=1);

namespace Notifications\Application;

use InvalidArgumentException;
use Platform\Contracts\SettingsPort;

final readonly class ResolveCrisisRecipients
{
    public function __construct(private SettingsPort $settings) {}

    /** @return list<string> */
    public function resolve(): array
    {
        $roles = $this->settings->resolve(key: 'ntf.crisis_recipient_roles');

        if (! is_array($roles) || $roles === [] || ! array_is_list($roles) || ! array_all($roles, fn (mixed $role): bool => is_string($role))) {
            throw new InvalidArgumentException('ntf.crisis_recipient_roles должен содержать непустой список ролей.');
        }

        /** @var list<string> $roles */
        return array_values(array_unique($roles));
    }
}
