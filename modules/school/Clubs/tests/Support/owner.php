<?php

declare(strict_types=1);

/*
 * Clubs owner fixtures for Clubs suites in the school service: foreign facts (accounts and
 * parent links) stay canonical Identity references and consumer doubles. School facts use the local
 * school providers and SchoolOrg factories; local ports are never replaced by these foreign-owner doubles.
 */

namespace Clubs\Tests\Support;

use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Application\Ports\Platform\SettingsPort;
use SchoolOrg\Domain\Models\School;

final class OwnerRef
{
    public function __construct(public readonly string $id, public readonly ?string $timezone = null) {}

    public function getKey(): string
    {
        return $this->id;
    }
}

final class OwnerDoubles implements ParentRelationshipReader, SettingsPort
{
    /** @var array<string, mixed> platform policy snapshot values (absent key = null) */
    public array $settings = [];

    private int $accounts = 0;

    /** @var array<string, array<string, true>> parent => students */
    public array $links = [];

    public static function bind(): self
    {
        $doubles = new self;
        foreach ([self::class, ParentRelationshipReader::class, SettingsPort::class] as $abstract) {
            app()->instance($abstract, $doubles);
        }

        return $doubles;
    }

    public static function current(): self
    {
        return app()->bound(self::class) ? app(self::class) : self::bind();
    }

    public function school(string $timezone = 'Europe/Moscow', bool $active = true): OwnerRef
    {
        $school = School::factory()->create(['timezone' => $timezone, 'is_active' => $active]);

        return new OwnerRef($school->id, $school->timezone);
    }

    /** Next canonical account seeded by the identity owner (tests/owner-boundaries.json); K1 rejects any other uuid. */
    public function account(): OwnerRef
    {
        $pool = json_decode((string) getenv('EDUFY_TEST_CANONICAL_ACCOUNTS'), true, flags: JSON_THROW_ON_ERROR);
        if (! isset($pool[$this->accounts])) {
            throw new \LogicException('Canonical account pool exhausted; extend tests/owner-boundaries.json.');
        }

        return new OwnerRef($pool[$this->accounts++]);
    }

    public function linkParent(string $parentId, string $studentId): void
    {
        $this->links[$parentId][$studentId] = true;
    }

    public function childrenAmong(string $parentId, array $studentIds): array
    {
        return array_values(array_filter($studentIds, fn (string $id): bool => isset($this->links[$parentId][$id])));
    }

    public function parentsForStudents(array $studentIds): array
    {
        $out = [];
        foreach ($this->links as $parent => $students) {
            foreach ($studentIds as $student) {
                if (isset($students[$student])) {
                    $out[$student][] = $parent;
                }
            }
        }

        return $out;
    }

    public function studentIdsForParent(string $parentId): array
    {
        return array_keys($this->links[$parentId] ?? []);
    }

    public function linksParentToStudent(string $parentId, string $studentId): bool
    {
        return isset($this->links[$parentId][$studentId]);
    }

    public function resolve(string $key, array $scopeIds = []): mixed
    {
        return $this->settings[$key] ?? null;
    }

    public function put(string $key, string $level, ?string $scopeId, mixed $value, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        $this->settings[$key] = $value;
    }

    public function forget(string $key, string $level, ?string $scopeId, ?string $updatedBy = null, ?int $expectedRevision = null): void
    {
        unset($this->settings[$key]);
    }

    public function resolveMany(array $keys, array $scopeIds = []): array
    {
        return array_combine($keys, array_map(fn (string $key): mixed => $this->resolve($key), $keys));
    }

    public function explain(string $key, array $scopeIds = [], bool $authoritative = false): array
    {
        return [];
    }

    public function registerScope(string $level, callable $authorize): void {}

    public function registerParents(string $level, callable $parents): void {}
}
