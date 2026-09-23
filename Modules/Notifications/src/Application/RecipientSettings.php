<?php

declare(strict_types=1);

namespace Notifications\Application;

use Identity\Contracts\SchoolMembershipReader;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\TenantContext;

/** Исторический адресат получает системные defaults; чужой user scope не обходится. */
final readonly class RecipientSettings
{
    public function __construct(private SettingsPort $settings, private TenantContext $tenant, private SchoolMembershipReader $memberships) {}

    public function integer(string $key, string $recipientId): int
    {
        $value = $this->resolve(key: $key, recipientId: $recipientId);
        if (! is_int($value)) {
            throw new \LogicException('Числовая настройка digest должна быть целым числом.');
        }

        return $value;
    }

    public function resolve(string $key, string $recipientId): mixed
    {
        $schoolId = $this->tenant->schoolId();
        if ($schoolId === null || in_array($schoolId, $this->memberships->schoolIds(userId: $recipientId), true)) {
            return $this->settings->resolve(key: $key, scopeIds: ['user' => $recipientId]);
        }

        return $this->tenant->runPlatform(operation: fn (): mixed => $this->settings->resolve(key: $key));
    }
}
