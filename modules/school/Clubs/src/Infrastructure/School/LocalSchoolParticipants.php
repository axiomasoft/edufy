<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\School;

use Clubs\Application\Ports\School\SchoolParticipants;
use Contingent\Contracts\SchoolParticipantsReader;

final readonly class LocalSchoolParticipants implements SchoolParticipants
{
    public function __construct(private SchoolParticipantsReader $reader) {}

    public function page(string $schoolId, ?string $cursor): array
    {
        $page = $this->reader->page(schoolId: $schoolId, cursor: $cursor);

        return ['ids' => $page['participant_ids'], 'next' => $page['next_cursor']];
    }
}
