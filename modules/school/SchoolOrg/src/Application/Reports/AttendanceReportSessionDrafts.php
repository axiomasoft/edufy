<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\ClassTermSessionInventoryReader;

final readonly class AttendanceReportSessionDrafts
{
    public function __construct(private ClassTermContextReader $contexts, private ClassTermSessionInventoryReader $sessions, private AttendanceReportDrafts $drafts) {}

    public function prepare(ClassTermSelection $selected, string $documentId, string $actorId, ?string $expectedContextRevision = null, ?string $expectedInventoryRevision = null): array
    {
        $context = $this->contexts->read($selected, $expectedContextRevision);
        $inventory = $this->sessions->read($context, $actorId, $expectedInventoryRevision);

        return ['selected' => $selected, 'context' => $context, 'inventory' => $inventory,
            'document' => $this->drafts->prepareObservedSessions($context, $inventory, $documentId, $actorId)];
    }
}
