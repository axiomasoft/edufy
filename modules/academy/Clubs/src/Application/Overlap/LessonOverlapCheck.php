<?php

declare(strict_types=1);

namespace Clubs\Application\Overlap;

use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Application\Ports\School\StudentLessonReader;
use Clubs\Application\Ports\School\StudentLessonReadState;
use Clubs\Contracts\ClubOverlapResult;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use DateTimeImmutable;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;

final readonly class LessonOverlapCheck
{
    public function __construct(private SettingsPort|\Closure|null $settings = null, private StudentLessonReader|\Closure|null $lessons = null, private AuditPort|\Closure|null $audit = null) {}

    /** @param list<string> $studentIds */
    public function check(?string $schoolId, array $studentIds, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): ClubOverlapResult
    {
        AcademyAdmission::require('academy.sessions.lesson_overlap');
        $configuredMode = $schoolId === null ? null : AcademyAdmission::resolve($this->settings, SettingsPort::class)->resolve(
            key: 'clubs.lesson_overlap_check_mode', scopeIds: ['school' => $schoolId],
        );
        $mode = is_string($configuredMode) ? OverlapMode::tryFrom($configuredMode) ?? OverlapMode::Warn : OverlapMode::Warn;
        if ($mode === OverlapMode::Off) {
            return $this->record($schoolId, $startsAt, $endsAt, new ClubOverlapResult(mode: $mode->value, outcome: 'unchecked'));
        }
        if ($schoolId === null) {
            return $this->record(null, $startsAt, $endsAt, new ClubOverlapResult(mode: $mode->value, outcome: 'not_applicable', reason: 'external_club'));
        }

        $results = AcademyAdmission::resolve($this->lessons, StudentLessonReader::class)->forInterval(schoolId: $schoolId, studentIds: $studentIds, startsAt: $startsAt, endsAt: $endsAt);
        $conflicts = [];
        foreach (array_values(array_unique($studentIds)) as $studentId) {
            $result = $results[$studentId] ?? null;
            if ($result === null || $result->state === StudentLessonReadState::Unavailable) {
                return $this->record($schoolId, $startsAt, $endsAt, new ClubOverlapResult(mode: $mode->value, outcome: 'unavailable', reason: $result === null ? 'invalid_result' : ($result->reason ?? 'owner_unavailable')));
            }
            if ($result->state === StudentLessonReadState::NotApplicable) {
                return $this->record($schoolId, $startsAt, $endsAt, new ClubOverlapResult(mode: $mode->value, outcome: 'not_applicable', reason: $result->reason));
            }
            foreach ($result->lessons as $lesson) {
                if ($lesson->startsAt < $endsAt && $lesson->endsAt > $startsAt) {
                    $conflicts[] = ['student_id' => $studentId, 'class_subject_id' => $lesson->classSubjectId, 'session_id' => $lesson->sessionId, 'starts_at' => $lesson->startsAt, 'ends_at' => $lesson->endsAt];
                }
            }
        }

        return $this->record($schoolId, $startsAt, $endsAt, new ClubOverlapResult(mode: $mode->value, outcome: $conflicts === [] ? 'clear' : 'conflict', lessons: $conflicts));
    }

    private function record(?string $schoolId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt, ClubOverlapResult $result): ClubOverlapResult
    {
        AcademyAdmission::resolve($this->audit, AuditPort::class)->write(new AuditRecord(
            action: 'club.lesson_overlap.checked',
            schoolId: $schoolId,
            objectType: 'club',
            payload: ['mode' => $result->mode, 'outcome' => $result->outcome, 'reason' => $result->reason, 'starts_at' => $startsAt->format(DATE_ATOM), 'ends_at' => $endsAt->format(DATE_ATOM)],
        ));

        return $result;
    }
}
