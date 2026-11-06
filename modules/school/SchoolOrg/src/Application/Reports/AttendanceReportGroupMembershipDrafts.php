<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervalsReader;
use SchoolOrg\Contracts\ClassTermSelection;

final readonly class AttendanceReportGroupMembershipDrafts
{
    public function __construct(private ClassTermContextReader $contexts, private ClassTermGroupMembershipIntervalsReader $memberships, private AttendanceReportDrafts $drafts) {}

    public function prepare(ClassTermSelection $selected, string $documentId, string $actorId, ?string $expectedContextRevision = null, ?string $expectedMembershipRevision = null, ?string $expectedTeachingRevision = null): array
    {
        $context = $this->contexts->read($selected, $expectedContextRevision);
        $memberships = $this->memberships->read($context, $actorId, $expectedMembershipRevision, $expectedTeachingRevision);

        return ['selected' => $selected, 'context' => $context, 'memberships' => $memberships,
            'document' => $this->drafts->prepareObservedGroupMemberships($context, $memberships, $documentId, $actorId)];
    }
}
