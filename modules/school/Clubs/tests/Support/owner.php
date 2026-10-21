<?php

declare(strict_types=1);

/*
 * Clubs owner fixtures for Clubs suites in the academy service: foreign facts (schools, accounts, parent links,
 * school memberships) are canonical uuids served by in-memory doubles of the Clubs consumer ports, never by
 * Identity/SchoolOrg models or tables.
 */

namespace Clubs\Tests\Support;

use Clubs\Application\Ports\Identity\ParentRelationshipReader;
use Clubs\Application\Ports\Identity\SchoolMembershipData;
use Clubs\Application\Ports\Identity\SchoolMembershipReader;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Application\Ports\School\ScheduleAudience;
use Clubs\Application\Ports\School\ScheduleCalendarDay;
use Clubs\Application\Ports\School\ScheduleSource;
use Clubs\Application\Ports\School\SchoolData;
use Clubs\Application\Ports\School\SchoolIntervals;
use Clubs\Application\Ports\School\SchoolReader;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Str;

final class OwnerRef
{
    public function __construct(public readonly string $id, public readonly ?string $timezone = null) {}

    public function getKey(): string
    {
        return $this->id;
    }
}

final class OwnerDoubles implements ParentRelationshipReader, ScheduleSource, SchoolIntervals, SchoolMembershipReader, SchoolReader, SettingsPort
{
    /** @var array<string, mixed> platform policy snapshot values (absent key = null) */
    public array $settings = [];

    /** @var array<string, list<ScheduleCalendarDay>> date => school calendar days */
    public array $calendar = [];

    /** @var array<string, true> student ids with a school lesson in every checked interval */
    public array $busy = [];

    private int $accounts = 0;

    /** @var array<string, SchoolData> */
    public array $schools = [];

    /** @var array<string, array<string, true>> parent => students */
    public array $links = [];

    /** @var array<string, array<string, SchoolMembershipData>> user => school => membership */
    public array $memberships = [];

    public static function bind(): self
    {
        $doubles = new self;
        foreach ([self::class, ParentRelationshipReader::class, ScheduleSource::class, SchoolIntervals::class, SchoolMembershipReader::class, SchoolReader::class, SettingsPort::class] as $abstract) {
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
        $id = (string) Str::uuid();
        $this->schools[$id] = new SchoolData($id, $timezone, $active);

        return new OwnerRef($id, $timezone);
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

    /** @param  list<string>  $positions */
    public function enrol(string $userId, string $schoolId, bool $student = false, bool $parent = false, array $positions = []): void
    {
        $this->memberships[$userId][$schoolId] = new SchoolMembershipData($student, $parent, $positions, []);
    }

    public function get(string $schoolId): ?SchoolData
    {
        return $this->schools[$schoolId] ?? null;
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

    public function schoolIds(string $userId): array
    {
        return array_keys($this->memberships[$userId] ?? []);
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        return $this->memberships[$userId][$schoolId] ?? new SchoolMembershipData(false, false, [], []);
    }

    public function activeStaffUserIds(): array
    {
        return $this->usersWith(fn (SchoolMembershipData $m): bool => $m->positions !== []);
    }

    public function adminDirectorStaffUserIds(): array
    {
        return $this->usersWith(fn (SchoolMembershipData $m): bool => array_intersect($m->positions, ['admin', 'director']) !== []);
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

    public function activeSchoolIds(?string $afterId = null, int $limit = 100): array
    {
        $ids = array_keys(array_filter($this->schools, fn (SchoolData $s): bool => $s->isActive));
        sort($ids);

        return array_slice(array_values(array_filter($ids, fn (string $id): bool => $afterId === null || $id > $afterId)), 0, $limit);
    }

    public function audiences(array $subjectIds): array
    {
        return [];
    }

    public function calendar(string $date): array
    {
        return $this->calendar[$date] ?? [];
    }

    public function assertRooms(array $roomIds): void {}

    public function termStartsOn(ScheduleAudience $audience, string $date): string
    {
        throw new \LogicException('No school term in the owner double.');
    }

    public function overlaps(string $schoolId, array $intervals): array
    {
        return array_values(array_map(fn (array $i): bool => isset($this->busy[$i['student_id']]), $intervals));
    }

    /** @return list<string> */
    private function usersWith(callable $match): array
    {
        $out = [];
        $key = app(TenantContext::class)->key();
        $school = $key->type === 'school' ? $key->id : null;
        foreach ($this->memberships as $user => $schools) {
            foreach ($schools as $schoolId => $m) {
                if (($school === null || $schoolId === $school) && $match($m)) {
                    $out[] = $user;
                    break;
                }
            }
        }

        return $out;
    }
}
