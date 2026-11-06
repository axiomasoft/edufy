<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use Contingent\Contracts\ClassRosterIntervalsReader;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;

/** Internal source consumer: no raw student/enrollment IDs or intervals leave this diagnostic draft path. */
final readonly class AttendanceReportRosterDrafts
{
    public function __construct(private ClassTermContextReader $contexts, private ClassRosterIntervalsReader $rosters, private AttendanceReportDrafts $drafts) {}

    /** @return array{selected: ClassTermSelection, context: ClassTermContext, document: array<string, mixed>} */
    public function prepare(ClassTermSelection $selected, string $documentId, string $actorId, ?string $expectedContextRevision = null, ?string $expectedRosterRevision = null): array
    {
        $context = $this->contexts->read($selected, $expectedContextRevision);
        $roster = $this->rosters->read($context, $actorId, $expectedRosterRevision);

        return ['selected' => $selected, 'context' => $context,
            'document' => $this->drafts->prepareObservedRoster($context, $roster, $documentId, $actorId)];
    }
}
