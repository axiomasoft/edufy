<?php

declare(strict_types=1);

namespace Notifications\Application;

use Notifications\Infrastructure\Composition\NotificationsAdmission;

use Notifications\Application\Ports\Identity\SchoolMembershipReader;
use Notifications\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;

/** Исторический адресат получает системные defaults; чужой user scope не обходится. */
final readonly class RecipientSettings
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private TenantContext|false|null $tenant = null,
        private SchoolMembershipReader|false|null $memberships = null,
    ) {}

    public function integer(string $key, string $recipientId): int
    {
        NotificationsAdmission::require('notifications.settings.recipient');
        $value = $this->resolve(key: $key, recipientId: $recipientId);
        if (! is_int($value)) {
            throw new \LogicException('Числовая настройка digest должна быть целым числом.');
        }

        return $value;
    }

    public function resolve(string $key, string $recipientId): mixed
    {
        NotificationsAdmission::require('notifications.settings.recipient');
        $schoolId = NotificationsAdmission::resolve($this->tenant, \Edufy\Kernel\Tenancy\TenantContext::class)->schoolId();
        if ($schoolId === null || in_array($schoolId, NotificationsAdmission::resolve($this->memberships, \Notifications\Application\Ports\Identity\SchoolMembershipReader::class)->schoolIds(userId: $recipientId), true)) {
            return NotificationsAdmission::resolve($this->settings, \Notifications\Application\Ports\Platform\SettingsPort::class)->resolve(key: $key, scopeIds: ['user' => $recipientId]);
        }

        return NotificationsAdmission::resolve($this->tenant, \Edufy\Kernel\Tenancy\TenantContext::class)->runPlatform(operation: fn (): mixed => NotificationsAdmission::resolve($this->settings, \Notifications\Application\Ports\Platform\SettingsPort::class)->resolve(key: $key));
    }
}
