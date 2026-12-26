<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use LogicException;

/** Typed installation scope. A null id is never the platform key. */
final readonly class TenantKey implements ScopeDescriptor
{
    /** @var list<string> */
    public const array TYPES = ['school', 'ministry', 'club', 'person', 'platform'];

    public function __construct(public string $type, public ?string $id)
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new LogicException('Неизвестный тип контура.');
        }
        if ($type === 'platform') {
            if ($id !== null) {
                throw new LogicException('Платформенный контур не имеет идентификатора.');
            }

            return;
        }
        if ($id === null || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) !== 1) {
            throw new LogicException('Контекст школы требует UUID.');
        }
    }

    public static function platform(): self
    {
        return new self('platform', null);
    }

    public function isPlatform(): bool
    {
        return $this->type === 'platform';
    }

    /**
     * Value of the stored school_id column. Only a school key has an id.
     * The platform key stores null. Every other key is denied, so null never means platform.
     */
    public function storedId(): ?string
    {
        if ($this->type === 'school') {
            return $this->id;
        }
        if ($this->isPlatform()) {
            return null;
        }

        throw new LogicException('Контур не хранит school_id.');
    }

    public static function assertColumn(TenantContext $tenant, mixed $columnId): void
    {
        if ($columnId !== null && ! is_string($columnId)) {
            throw new LogicException('school_id должен быть uuid-строкой или null.');
        }
        $key = $tenant->key();
        if ($key->type === 'school') {
            if ($columnId !== $key->id) {
                throw new LogicException('Доступ к другой школе запрещён.');
            }

            return;
        }
        if ($columnId !== null) {
            throw new LogicException('Доступ к другой школе запрещён.');
        }
    }

    public function type(): string
    {
        return $this->type;
    }

    public function columnName(): ?string
    {
        return 'school_id';
    }

    public function storedValue(): ?string
    {
        return $this->storedId();
    }

    public function allowsNullableScope(): bool
    {
        return false;
    }

    /**
     * Generic value assertion for any ScopeDescriptor (used by TenantSqlGuard).
     */
    public static function assertScopeValue(ScopeDescriptor $scope, mixed $columnValue): void
    {
        if ($columnValue !== null && ! is_string($columnValue)) {
            throw new LogicException('Scope column value must be a string or null.');
        }

        $expected = $scope->storedValue();
        if ($expected !== null) {
            if ($columnValue !== $expected) {
                throw new LogicException('Cross-scope data access is forbidden.');
            }

            return;
        }

        if ($columnValue !== null) {
            throw new LogicException('Cross-scope data access is forbidden.');
        }
    }
}
