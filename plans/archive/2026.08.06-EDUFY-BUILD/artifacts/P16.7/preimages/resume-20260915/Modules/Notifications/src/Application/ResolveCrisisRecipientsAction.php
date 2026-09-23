<?php

declare(strict_types=1);

namespace Notifications\Application;

use InvalidArgumentException;
use Platform\Contracts\SettingsPort;

final readonly class ResolveCrisisRecipientsAction
{
    public function __construct(private SettingsPort $settings) {}

    /** @return list<string> */
    public function resolve(): array
    {
        $roles = $this->settings->resolve(key: 'ntf.crisis_recipient_roles');

        if (! is_array($roles) || $roles === [] || ! array_is_list($roles) || ! array_all($roles, 'is_string')) {
            throw new InvalidArgumentException('ntf.crisis_recipient_roles должен содержать непустой список ролей.');
        }

        return array_values(array_unique($roles));
    }
}
