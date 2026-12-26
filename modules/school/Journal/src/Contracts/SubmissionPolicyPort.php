<?php

declare(strict_types=1);

namespace Journal\Contracts;

use SchoolOrg\Contracts\JournalSubjectData;

/** Policy port checking whether an actor may mutate a class subject submission. */
interface SubmissionPolicyPort
{
    public function write(string $actorId, string $subjectId, ?string $plannedTeacherId = null): JournalSubjectData;
}
