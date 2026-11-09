<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;

/** Internal diagnostic path, without HTTP, persistence or report permission admission. */
final readonly class AttendanceReportContextDrafts
{
    public function __construct(private ClassTermContextReader $contexts, private AttendanceReportDrafts $drafts) {}

    /** @return array{selected: ClassTermSelection, context: ClassTermContext, document: array<string, mixed>} */
    public function prepare(ClassTermSelection $selected, string $documentId, string $authorId, ?string $expectedContextRevision = null): array
    {
        $context = $this->contexts->read($selected, $expectedContextRevision);

        return ['selected' => $selected, 'context' => $context,
            'document' => $this->drafts->prepareObservedContext($context, $documentId, $authorId)];
    }
}
