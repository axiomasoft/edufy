<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

final readonly class AttendanceReportApprovalPreview
{
    /**
     * @param  list<string>  $blockers
     */
    public function __construct(
        public string $previewId,
        public string $operationId,
        public string $actorId,
        public string $schoolId,
        public string $documentId,
        public int $revision,
        public string $effect,
        public string $contentSha256,
        public string $sourceBindingSha256,
        public string $bindingSha256,
        public string $issuedAt,
        public string $expiresAt,
        public bool $confirmable,
        public array $blockers,
    ) {}
}
