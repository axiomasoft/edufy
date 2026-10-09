<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Detectors;

use Illuminate\Support\Facades\DB;
use Platform\Domain\Models\ModelSnapshot;

/**
 * D94 (adapted): partial unique index ai_tasks_active_subject_uniq replaces ai_task_slots.
 */
final readonly class ActiveSlotEquivalenceDetector
{
    public function __construct(private DuplicateActiveSubjectDetector|false|null $duplicateActiveSubject = null) {}

    /**
     * Confirmable agents must bind active runs to a subject slot.
     *
     * @return list<string>
     */
    public function taskIdsWithoutSubjectSlot(): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.detectors.activeslotequivalencedetector.taskIdsWithoutSubjectSlot');
        return ModelSnapshot::stringList(DB::table('ai_tasks')
            ->whereIn('status', AiTaskDetectorSupport::ACTIVE_STATUSES)
            ->whereNotIn('agent_code', AiTaskDetectorSupport::PRESCREEN_AGENT_CODES)
            ->whereNull('subject_id')
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }

    /**
     * Prescreen agents must not hold confirmable active-subject slots.
     *
     * @return list<string>
     */
    public function prescreenTaskIdsHoldingSlot(): array
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.infrastructure.detectors.activeslotequivalencedetector.prescreenTaskIdsHoldingSlot');
        return ModelSnapshot::stringList(DB::table('ai_tasks')
            ->whereIn('agent_code', AiTaskDetectorSupport::PRESCREEN_AGENT_CODES)
            ->whereIn('status', AiTaskDetectorSupport::ACTIVE_STATUSES)
            ->whereNotNull('subject_id')
            ->orderBy('id')
            ->pluck('id')
            ->all());
    }

    /** @return list<string> */
    public function duplicateActiveSubjectTaskIds(): array
    {
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->duplicateActiveSubject, \AiCore\Infrastructure\Detectors\DuplicateActiveSubjectDetector::class)->taskIds();
    }
}
