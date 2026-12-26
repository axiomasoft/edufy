<?php

declare(strict_types=1);

namespace Journal\Application\Marks;

use Contingent\Contracts\JournalStudentReader;
use Illuminate\Support\Facades\DB;
use Journal\Application\Policies\JournalPolicy;
use Journal\Application\Ports\Platform\SettingsPort;
use Journal\Contracts\BehaviorWriter;
use Journal\Contracts\JournalException;
use Journal\Domain\Events\BehaviorRecorded;
use Journal\Domain\Models\BehaviorNote;
use Journal\Domain\Models\ClassSession;
use SchoolOrg\Contracts\JournalSubjectReader;

final readonly class BehaviorNoteWriter implements BehaviorWriter
{
    public function __construct(private JournalPolicy $policy, private SettingsPort $settings, private JournalEvents $events, private JournalStudentReader $students, private JournalSubjectReader $subjects) {}

    public function record(string $studentId, string $sessionId, string $kind, string $text, string $actorId, ?bool $visibleToParent = null): string
    {
        if (! in_array($kind, ['remark', 'praise'], true) || trim($text) === '') {
            throw new JournalException('Укажите замечание или похвалу и её текст.');
        }

        return DB::transaction(callback: function () use ($studentId, $sessionId, $kind, $text, $actorId, $visibleToParent): string {
            $session = ClassSession::query()->findOrFail($sessionId);
            $subject = $this->policy->write(actorId: $actorId, subjectId: $session->class_subject_id, plannedTeacherId: $session->conducted_by);
            if ($session->status !== 'held' || ! $this->students->enrolled(studentId: $studentId, date: $session->date->toDateString(), classId: $subject->classId)
                || $subject->groupId !== null && ! $this->subjects->groupContains(groupId: $subject->groupId, studentId: $studentId, date: $session->date->toDateString())) {
                throw new JournalException('Замечание требует проведённого урока и ученика его аудитории.');
            }
            $visible = $visibleToParent ?? (bool) $this->settings->resolve(key: 'jrn.behavior_note_parent_visible_default', scopeIds: ['school' => $subject->schoolId]);
            $note = BehaviorNote::query()->create(attributes: ['school_id' => $subject->schoolId, 'student_id' => $studentId, 'class_session_id' => $sessionId, 'author_id' => $actorId, 'kind' => $kind, 'text' => $text, 'is_visible_to_parent' => $visible]);
            $this->events->publish(class: BehaviorRecorded::class, payload: ['note_id' => $note->id, 'student_id' => $studentId], actorId: $actorId);

            return $note->id;
        });
    }
}
