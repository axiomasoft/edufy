<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/** Local SQL mutation participation only; no history, completeness or report authority. */
interface ReportingCapture
{
    /** Lock the shared counter in the caller's active default-connection transaction, before owning locks. */
    public function lockBeforeMutation(): void;

    /** Observe a committed prefix; refuse provisional changes in the caller's transaction. */
    public function capture(): ReportingCaptureCut;
}
