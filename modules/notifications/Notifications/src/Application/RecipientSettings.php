<?php

declare(strict_types=1);

namespace Notifications\Application;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Notifications\Application\Ports\Identity\SchoolMembershipReader;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Infrastructure\Composition\NotificationsAdmission;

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
        $schoolId = NotificationsAdmission::resolve($this->tenant, TenantContext::class)->key()->storedId();
        if ($schoolId === null || in_array($schoolId, NotificationsAdmission::resolve($this->memberships, SchoolMembershipReader::class)->schoolIds(userId: $recipientId), true)) {
            return NotificationsAdmission::resolve($this->settings, SettingsPort::class)->resolve(key: $key, scopeIds: ['user' => $recipientId]);
        }

        return NotificationsAdmission::resolve($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), operation: fn (): mixed => NotificationsAdmission::resolve($this->settings, SettingsPort::class)->resolve(key: $key));
    }
}
