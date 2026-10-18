<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\Platform;

/** Local consumer copy of Platform/Contracts/SettingsPort (owner: platform); availability follows the configured owner protocol. */
interface SettingsPort
{
    /**
     * @param  array<string, string>  $scopeIds  Идентификаторы по ключам реестра ступеней.
     */
    public function resolve(string $key, array $scopeIds = []): mixed;

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void;

    public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void;

    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $scopeIds
     * @return array<string, mixed>
     */
    public function resolveMany(array $keys, array $scopeIds = []): array;

    /**
     * @param  array<string, string>  $scopeIds
     * @return array<string, mixed>
     */
    public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array;

    /** Проверка владельца: (scopeId, schoolId, isPlatform) → bool; не хранит контекст worker. */
    public function registerScope(string $level, callable $authorize): void;

    /** Owner callback: (scopeId) → map of validated immediate parent level IDs. */
    public function registerParents(string $level, callable $parents): void;
}
