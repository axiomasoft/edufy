<?php

declare(strict_types=1);

namespace Notifications\Application;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Application\Ports\School\SchoolMembershipReader;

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
        RuntimeOwnerAdmission::requireFor('notifications.settings.recipient', 'notifications');
        $value = $this->resolve(key: $key, recipientId: $recipientId);
        if (! is_int($value)) {
            throw new \LogicException('Числовая настройка digest должна быть целым числом.');
        }

        return $value;
    }

    public function resolve(string $key, string $recipientId): mixed
    {
        RuntimeOwnerAdmission::requireFor('notifications.settings.recipient', 'notifications');
        $schoolId = RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->key()->storedId();
        if ($schoolId === null || in_array($schoolId, RuntimeOwnerAdmission::resolveCollaborator($this->memberships, SchoolMembershipReader::class)->schoolIds(userId: $recipientId), true)) {
            return RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: $key, scopeIds: ['user' => $recipientId]);
        }

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(TenantKey::platform(), operation: fn (): mixed => RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(key: $key));
    }
}
