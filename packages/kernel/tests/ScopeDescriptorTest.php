<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tests;

use Edufy\Kernel\Tenancy\ScopeDescriptor;
use Edufy\Kernel\Tenancy\TenantKey;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScopeDescriptorTest extends TestCase
{
    private const UUID = '01920000-0000-7000-8000-0000000000a1';

    public function test_school_and_platform_descriptors(): void
    {
        foreach ([new TenantKey('school', self::UUID), TenantKey::platform()] as $key) {
            self::assertInstanceOf(ScopeDescriptor::class, $key);
            self::assertSame($key->type, $key->type());
            self::assertSame('school_id', $key->columnName());
            self::assertSame($key->id, $key->storedValue());
            self::assertFalse($key->allowsNullableScope());
        }
    }

    public static function unsupportedTypes(): array
    {
        return [['ministry'], ['club'], ['person']];
    }

    #[DataProvider('unsupportedTypes')]
    public function test_other_keys_have_no_stored_value(string $type): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Контур не хранит school_id.');
        (new TenantKey($type, self::UUID))->storedValue();
    }

    public function test_workspace_and_global_scopes_accept_their_own_value(): void
    {
        foreach ([self::UUID, null] as $value) {
            $scope = new WorkspaceScopeDescriptor($value);
            TenantKey::assertScopeValue($scope, $value);
            self::assertSame($value, $scope->storedValue());
        }
    }

    public static function invalidValues(): array
    {
        return [
            [self::UUID, '01920000-0000-7000-8000-0000000000b2', 'Cross-scope data access is forbidden.'],
            [self::UUID, null, 'Cross-scope data access is forbidden.'],
            [self::UUID, 123, 'Scope column value must be a string or null.'],
            [null, self::UUID, 'Cross-scope data access is forbidden.'],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_rejects_invalid_bindings(?string $expected, mixed $value, string $message): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage($message);
        TenantKey::assertScopeValue(new WorkspaceScopeDescriptor($expected), $value);
    }
}

final readonly class WorkspaceScopeDescriptor implements ScopeDescriptor
{
    public function __construct(private ?string $value) {}

    public function type(): string
    {
        return 'workspace';
    }

    public function columnName(): ?string
    {
        return 'workspace_id';
    }

    public function storedValue(): ?string
    {
        return $this->value;
    }

    public function allowsNullableScope(): bool
    {
        return false;
    }
}
