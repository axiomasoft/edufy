<?php

declare(strict_types=1);

namespace AiCore\Tests\Support;

use AiCore\Application\Ports\Identity\CrisisStakeholderReader;
use AiCore\Application\Ports\Identity\SchoolMembershipData;
use AiCore\Application\Ports\Identity\SchoolMembershipReader;
use Edufy\Kernel\Tenancy\TenantContext;

/** Current owner facts for isolated AI access tests; no foreign model or persistence. */
final class CrisisAccessWorld implements CrisisStakeholderReader, SchoolMembershipReader
{
    /** @var array<string, array<string, SchoolMembershipData>> */
    public array $memberships = [];

    /** @var array<string, array<string, list<string>>> */
    public array $recipients = [];

    public static function bind(): self
    {
        $world = new self;
        app()->instance(SchoolMembershipReader::class, $world);
        app()->instance(CrisisStakeholderReader::class, $world);

        return $world;
    }

    public function enroll(string $schoolId, string $studentId): void
    {
        $this->memberships[$schoolId][$studentId] = new SchoolMembershipData(true, false, [], []);
    }

    public function director(string $schoolId, string $actorId): void
    {
        $this->memberships[$schoolId][$actorId] = new SchoolMembershipData(false, false, ['director'], []);
    }

    public function inSchool(string $userId, string $schoolId): SchoolMembershipData
    {
        return $this->memberships[$schoolId][$userId] ?? new SchoolMembershipData(false, false, [], []);
    }

    public function schoolIds(string $userId): array
    {
        return array_keys(array_filter($this->memberships, fn (array $members): bool => isset($members[$userId])));
    }

    public function recipientUserIds(string $studentId, array $roles): array
    {
        return $this->recipients[app(TenantContext::class)->key()->storedId()][$studentId] ?? [];
    }
}
