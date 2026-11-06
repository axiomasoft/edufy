<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

/** Diagnostic data only; never a confirmation token or evidence of current actor authority. */
final readonly class AttendanceReportPreview
{
    public bool $confirmable;

    /**
     * @param  array<string, mixed>  $document
     * @param  list<string>  $blockers
     */
    public function __construct(public array $document, public array $blockers)
    {
        $this->confirmable = false;
    }
}
