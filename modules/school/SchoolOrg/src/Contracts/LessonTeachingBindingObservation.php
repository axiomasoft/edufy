<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

final readonly class LessonTeachingBindingObservation
{
    public function __construct(
        public string $status,
        public string $schoolId,
        public string $learnerId,
        public string $classSubjectId,
        public ?string $disciplineId,
        public ?string $classId,
        public ?string $groupId,
        public ?string $teacherId,
        public bool $aiEnabled,
        public string $teachingRevision,
        public string $observedAt,
        public ?string $reason = null,
    ) {}

    /**
     * @return array{
     *     status: string,
     *     school_id: string,
     *     learner_id: string,
     *     class_subject_id: string,
     *     discipline_id: ?string,
     *     class_id: ?string,
     *     group_id: ?string,
     *     teacher_id: ?string,
     *     ai_enabled: bool,
     *     teaching_revision: string,
     *     observed_at: string,
     *     reason: ?string
     * }
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'school_id' => $this->schoolId,
            'learner_id' => $this->learnerId,
            'class_subject_id' => $this->classSubjectId,
            'discipline_id' => $this->disciplineId,
            'class_id' => $this->classId,
            'group_id' => $this->groupId,
            'teacher_id' => $this->teacherId,
            'ai_enabled' => $this->aiEnabled,
            'teaching_revision' => $this->teachingRevision,
            'observed_at' => $this->observedAt,
            'reason' => $this->reason,
        ];
    }
}
