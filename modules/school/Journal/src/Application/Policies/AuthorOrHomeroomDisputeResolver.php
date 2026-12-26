<?php

declare(strict_types=1);

namespace Journal\Application\Policies;

use Edufy\Kernel\Tenancy\TenantContext;
use Journal\Application\Ports\School\SchoolMembershipReader;
use Journal\Contracts\DisputeResolver;
use Journal\Contracts\JournalException;

final readonly class AuthorOrHomeroomDisputeResolver implements DisputeResolver
{
    public function __construct(private TenantContext $tenant, private SchoolMembershipReader $memberships) {}

    public function authorize(string $actorId, string $gradedBy, ?string $classId): void
    {
        $schoolId = $this->tenant->key()->storedId() ?? throw new JournalException('Разбор спора требует школьного контекста.');
        $facts = $this->memberships->inSchool(userId: $actorId, schoolId: $schoolId);
        if ($facts->positions !== [] && $actorId === $gradedBy
            || $classId !== null && in_array($classId, $facts->homeroomClassIds, true)) {
            return;
        }

        throw new JournalException('Разрешить спор может автор оценки или классный руководитель.');
    }
}
