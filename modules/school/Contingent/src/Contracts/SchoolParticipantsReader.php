<?php

declare(strict_types=1);

namespace Contingent\Contracts;

/**
 * Owner-public page of school participants: students with an active or academic-leave SchoolEnrollment in the
 * school, distinct, keyset-paged by student id (100 per page). Runs in the caller's tenant context; it grants no authority.
 */
interface SchoolParticipantsReader
{
    /**
     * @param  string|null  $cursor  last student id of the previous page; null or '' starts from the beginning
     * @return array{participant_ids: list<string>, next_cursor: string|null} next_cursor is the last id only when the page holds 100 ids
     */
    public function page(string $schoolId, ?string $cursor): array;
}
