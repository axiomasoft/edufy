<?php

declare(strict_types=1);

namespace Platform\Contracts;

interface SettingsPort
{
    /** @param array<string, string> $scopeIds Идентификаторы по ключам реестра ступеней. */
    public function resolve(string $key, array $scopeIds = []): mixed;

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null): void;

    /** Проверка владельца: (scopeId, schoolId, isPlatform) → bool; не хранит контекст worker. */
    public function registerScope(string $level, callable $authorize): void;
}
