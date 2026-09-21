<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use AiCore\Contracts\HomeworkIntegrityScan;
use AiCore\Domain\Models\AiTask;
use Platform\Domain\Models\ModelSnapshot;

final readonly class UnconfirmedDomainAttestationDetector
{
    public function __construct(private HomeworkIntegrityScan $scan) {}

    /** @return list<string> */
    public function markIds(): array
    {
        return $this->unattestedIds(
            pairs: $this->scan->aiConfirmedMarksWithTask(),
            statuses: AiTaskDetectorSupport::ATTESTED_STATUSES,
        );
    }

    /** @return list<string> */
    public function submissionIds(): array
    {
        return $this->unattestedIds(
            pairs: $this->scan->returnedSubmissionsWithTask(),
            statuses: ['completed'],
        );
    }

    /**
     * @param  list<array{id: string, ai_task_id: string}>  $pairs
     * @param  list<string>  $statuses
     * @return list<string>
     */
    private function unattestedIds(array $pairs, array $statuses): array
    {
        $taskIds = array_values(array_unique(array_column($pairs, 'ai_task_id')));
        $attested = $taskIds === []
            ? []
            : ModelSnapshot::stringList(AiTask::query()
                ->whereIn('id', $taskIds)
                ->whereIn('status', $statuses)
                ->pluck('id')
                ->all());
        $attestedLookup = array_fill_keys($attested, true);
        $ids = [];
        foreach ($pairs as $pair) {
            if (! isset($attestedLookup[$pair['ai_task_id']])) {
                $ids[] = $pair['id'];
            }
        }

        return $ids;
    }
}
