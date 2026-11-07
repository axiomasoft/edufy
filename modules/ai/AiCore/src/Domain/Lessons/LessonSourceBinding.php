<?php

declare(strict_types=1);

namespace AiCore\Domain\Lessons;

use InvalidArgumentException;
use LogicException;

/**
 * Immutable owner-verified source binding for a lesson session (I09).
 * Keeps learner-declared LessonIntent strictly separate from owner revisions and observed_at timestamps.
 */
final readonly class LessonSourceBinding
{
    public string $bindingRevision;

    /**
     * @param  array<string, string>  $observedAt
     * @param  array<string, mixed>  $materialPassage
     */
    public function __construct(
        public string $branch,
        public LessonIntent $intent,
        public string $learnerId,
        public ?string $schoolId,
        public string $classId,
        public ?string $groupId,
        public ?string $classSubjectId,
        public ?string $disciplineId,
        public ?string $teacherId,
        public ?string $timetableEntryId,
        public ?string $periodId,
        public ?string $lessonDate,
        public ?string $assignmentId,
        public string $topicId,
        public string $entryId,
        public int $sectionIndex,
        public int $materialRevision,
        public ?string $teachingRevision,
        public ?string $scheduleRevision,
        public ?string $assignmentRevision,
        public int $admissionRevision,
        public array $materialPassage,
        public array $observedAt,
        public bool $held = false,
    ) {
        if (! in_array($this->branch, ['scheduled', 'assignment', 'independent'], true)) {
            throw new InvalidArgumentException('Unsupported lesson binding branch.');
        }
        if ($this->held) {
            throw new LogicException('LessonSourceBinding may never claim a scheduled slot was held.');
        }
        if ($this->branch === 'scheduled' && ($this->schoolId === null || $this->classSubjectId === null || $this->scheduleRevision === null || $this->teachingRevision === null)) {
            throw new InvalidArgumentException('Scheduled lesson binding requires school, class_subject, teaching_revision, and schedule_revision.');
        }
        if ($this->branch === 'assignment' && ($this->schoolId === null || $this->assignmentId === null || $this->assignmentRevision === null || $this->teachingRevision === null)) {
            throw new InvalidArgumentException('Assignment lesson binding requires school, assignment_id, assignment_revision, and teaching_revision.');
        }

        // Deterministic content/source revision hash: excludes observed_at and learner goal text.
        $this->bindingRevision = hash('sha256', (string) json_encode([
            'branch' => $this->branch,
            'learner_id' => $this->learnerId,
            'school_id' => $this->schoolId,
            'class_id' => $this->classId,
            'group_id' => $this->groupId,
            'class_subject_id' => $this->classSubjectId,
            'discipline_id' => $this->disciplineId,
            'teacher_id' => $this->teacherId,
            'timetable_entry_id' => $this->timetableEntryId,
            'period_id' => $this->periodId,
            'lesson_date' => $this->lessonDate,
            'assignment_id' => $this->assignmentId,
            'topic_id' => $this->topicId,
            'entry_id' => $this->entryId,
            'section_index' => $this->sectionIndex,
            'material_revision' => $this->materialRevision,
            'teaching_revision' => $this->teachingRevision,
            'schedule_revision' => $this->scheduleRevision,
            'assignment_revision' => $this->assignmentRevision,
            'admission_revision' => $this->admissionRevision,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'branch' => $this->branch,
            'intent' => [
                'goal' => $this->intent->goal,
                'mode' => $this->intent->mode->value,
                'instructions' => $this->intent->instructions(),
            ],
            'learner_id' => $this->learnerId,
            'school_id' => $this->schoolId,
            'class_id' => $this->classId,
            'group_id' => $this->groupId,
            'class_subject_id' => $this->classSubjectId,
            'discipline_id' => $this->disciplineId,
            'teacher_id' => $this->teacherId,
            'timetable_entry_id' => $this->timetableEntryId,
            'period_id' => $this->periodId,
            'lesson_date' => $this->lessonDate,
            'assignment_id' => $this->assignmentId,
            'topic_id' => $this->topicId,
            'entry_id' => $this->entryId,
            'section_index' => $this->sectionIndex,
            'material_revision' => $this->materialRevision,
            'teaching_revision' => $this->teachingRevision,
            'schedule_revision' => $this->scheduleRevision,
            'assignment_revision' => $this->assignmentRevision,
            'admission_revision' => $this->admissionRevision,
            'binding_revision' => $this->bindingRevision,
            'observed_at' => $this->observedAt,
            'held' => false,
        ];
    }
}
