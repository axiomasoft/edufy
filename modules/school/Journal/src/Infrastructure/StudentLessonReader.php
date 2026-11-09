<?php

declare(strict_types=1);

namespace Journal\Infrastructure;

use Contingent\Contracts\JournalStudentReader;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Journal\Application\Ports\Identity\AccountReader;
use Journal\Contracts\StudentLessonData;
use Journal\Contracts\StudentLessonReader as StudentLessonReaderContract;
use Journal\Contracts\StudentLessonReadResult;
use Journal\Contracts\StudentLessonReadState;
use Journal\Domain\Models\ClassSession;
use LogicException;
use SchoolOrg\Contracts\JournalSubjectReader;
use SchoolOrg\Contracts\SchoolReader;
use Throwable;
use Timetable\Contracts\LessonPeriodRequest;
use Timetable\Contracts\LessonWindowData;
use Timetable\Contracts\LessonWindowReader;

final readonly class StudentLessonReader implements StudentLessonReaderContract
{
    public function __construct(
        private TenantContext $tenant,
        private AccountReader $accounts,
        private JournalStudentReader $students,
        private JournalSubjectReader $subjects,
        private SchoolReader $schools,
        private LessonWindowReader $windows,
    ) {}

    /**
     * @param  list<string>  $studentIds
     * @return array<string, StudentLessonReadResult>
     */
    public function forInterval(string $schoolId, array $studentIds, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): array
    {
        $this->assertContext(schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt);
        /** @var array<string, true> $uniqueIds */
        $uniqueIds = [];
        foreach ($studentIds as $studentId) {
            $uniqueIds[$studentId] = true;
        }
        /** @var list<string> $ids */
        $ids = array_keys($uniqueIds);

        try {
            $school = $this->schools->get($schoolId);
            $timezone = $school !== null ? new DateTimeZone($school->timezone) : null;
            if ($timezone === null) {
                return $this->unavailable(ids: $ids, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, reason: 'unknown_timezone');
            }
            $known = array_flip($this->accounts->notificationRecipientIds($ids));
            $enrollment = $this->schoolEnrollment(ids: $ids, startsAt: $startsAt, endsAt: $endsAt, timezone: $timezone);
            $windows = $this->windows->effectiveForInterval(schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt);
            if (! $windows->complete) {
                return $this->unavailable(ids: $ids, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, reason: $windows->reason ?? 'incomplete_schedule');
            }
            $sessions = ClassSession::query()
                ->whereBetween('date', [$startsAt->setTimezone($timezone)->format('Y-m-d'), $endsAt->modify('-1 second')->setTimezone($timezone)->format('Y-m-d')])
                ->whereIn('status', ['held', 'cancelled'])
                ->get()
                ->keyBy(fn (ClassSession $session): string => $session->class_subject_id.':'.$session->date->format('Y-m-d').':'.($session->period_id ?? ''));
            $protected = $this->protectedLessons(
                schoolId: $schoolId,
                sessions: $sessions->all(),
                startsAt: $startsAt,
                endsAt: $endsAt,
            );
            if ($protected === null) {
                return $this->unavailable(ids: $ids, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, reason: 'unknown_period_time');
            }
            /** @var array<string, list<StudentLessonData>> $byStudent */
            $byStudent = array_fill_keys($ids, []);
            $effective = [];
            foreach ($windows->lessons as $lesson) {
                if ($lesson->classSubjectId === null) {
                    continue;
                }
                $key = $this->lessonKey(classSubjectId: $lesson->classSubjectId, date: $lesson->date, periodId: $lesson->periodId);
                if (isset($protected[$key])) {
                    $lesson = $protected[$key];
                }
                if ($lesson->status === 'cancelled') {
                    continue;
                }
                $effective[$key] = $lesson;
            }
            foreach ($protected as $key => $lesson) {
                if ($lesson->status !== 'cancelled') {
                    $effective[$key] = $lesson;
                }
            }
            foreach ($effective as $lesson) {
                $classSubjectId = $lesson->classSubjectId;
                if ($classSubjectId === null) {
                    continue;
                }
                $eligible = $lesson->groupId === null
                    ? $this->students->enrolledAmong(studentIds: $ids, date: $lesson->date, classId: $lesson->classId)
                    : $this->subjects->groupMembersAmong(groupId: $lesson->groupId, studentIds: $ids, date: $lesson->date);
                foreach ($eligible as $studentId) {
                    if (isset($enrollment[$lesson->date][$studentId])) {
                        $byStudent[$studentId][] = new StudentLessonData(classSubjectId: $classSubjectId, sessionId: $sessions->get($this->lessonKey(classSubjectId: $classSubjectId, date: $lesson->date, periodId: $lesson->periodId))?->id, startsAt: $lesson->startsAt, endsAt: $lesson->endsAt);
                    }
                }
            }
            /** @var array<string, StudentLessonReadResult> $results */
            $results = [];
            foreach ($ids as $id) {
                if (! isset($known[$id])) {
                    $results[$id] = $this->result(studentId: $id, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, state: StudentLessonReadState::Unavailable, reason: 'unknown_student');
                } elseif ($this->neverEnrolled(studentId: $id, enrollment: $enrollment)) {
                    $results[$id] = $this->result(studentId: $id, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, state: StudentLessonReadState::NotApplicable, reason: 'no_enrollment_in_club_school');
                } elseif ($this->incompletelyEnrolled(studentId: $id, enrollment: $enrollment)) {
                    $results[$id] = $this->result(studentId: $id, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, state: StudentLessonReadState::Unavailable, reason: 'incomplete_membership');
                } else {
                    $results[$id] = new StudentLessonReadResult(studentId: $id, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, state: StudentLessonReadState::Complete, lessons: $byStudent[$id], reason: null);
                }
            }

            return $results;
        } catch (Throwable) {
            return $this->unavailable(ids: $ids, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, reason: 'owner_unavailable');
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, true>>
     */
    private function schoolEnrollment(array $ids, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt, DateTimeZone $timezone): array
    {
        /** @var array<string, array<string, true>> $enrollment */
        $enrollment = [];
        for ($date = $startsAt->setTimezone($timezone)->setTime(0, 0); $date <= $endsAt->modify('-1 second')->setTimezone($timezone)->setTime(0, 0); $date = $date->modify('+1 day')) {
            $enrollment[$date->format('Y-m-d')] = array_fill_keys($this->students->enrolledAmong(studentIds: $ids, date: $date->format('Y-m-d')), true);
        }

        return $enrollment;
    }

    /** @param array<string, array<string, true>> $enrollment */
    private function neverEnrolled(string $studentId, array $enrollment): bool
    {
        foreach ($enrollment as $students) {
            if (isset($students[$studentId])) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, array<string, true>> $enrollment */
    private function incompletelyEnrolled(string $studentId, array $enrollment): bool
    {
        foreach ($enrollment as $students) {
            if (! isset($students[$studentId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, StudentLessonReadResult>
     */
    private function unavailable(array $ids, string $schoolId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt, string $reason): array
    {
        /** @var array<string, StudentLessonReadResult> $results */
        $results = [];
        foreach ($ids as $id) {
            $results[$id] = $this->result(studentId: $id, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, state: StudentLessonReadState::Unavailable, reason: $reason);
        }

        return $results;
    }

    private function result(string $studentId, string $schoolId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt, StudentLessonReadState $state, string $reason): StudentLessonReadResult
    {
        return new StudentLessonReadResult(studentId: $studentId, schoolId: $schoolId, startsAt: $startsAt, endsAt: $endsAt, state: $state, lessons: [], reason: $reason);
    }

    /**
     * @param  array<string, ClassSession>  $sessions
     * @return array<string, LessonWindowData>|null
     */
    private function protectedLessons(string $schoolId, array $sessions, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): ?array
    {
        if ($sessions === []) {
            return [];
        }
        $requests = [];
        foreach ($sessions as $session) {
            if (! is_string($session->period_id) || ($session->class_id === null && $session->group_id === null)) {
                return null;
            }
            $requests[] = new LessonPeriodRequest(periodId: $session->period_id, date: $session->date->format('Y-m-d'));
        }
        $periods = $this->windows->periodWindows(schoolId: $schoolId, requests: $requests);
        if (! $periods->complete) {
            return null;
        }
        $windows = [];
        foreach ($periods->lessons as $period) {
            $windows[$period->date.':'.($period->periodId ?? '')] = $period;
        }
        $protected = [];
        foreach ($sessions as $session) {
            $period = $windows[$session->date->format('Y-m-d').':'.$session->period_id] ?? null;
            if ($period === null) {
                return null;
            }
            if ($period->startsAt >= $endsAt || $period->endsAt <= $startsAt) {
                continue;
            }
            $protected[$this->lessonKey(classSubjectId: $session->class_subject_id, date: $session->date->format('Y-m-d'), periodId: $session->period_id)] = new LessonWindowData(
                classSubjectId: $session->class_subject_id,
                date: $session->date->format('Y-m-d'),
                periodId: $session->period_id,
                classId: $session->class_id,
                groupId: $session->group_id,
                status: $session->status,
                startsAt: $period->startsAt,
                endsAt: $period->endsAt,
            );
        }

        return $protected;
    }

    private function lessonKey(string $classSubjectId, string $date, ?string $periodId): string
    {
        return $classSubjectId.':'.$date.':'.($periodId ?? '');
    }

    private function assertContext(string $schoolId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt): void
    {
        if ($startsAt >= $endsAt || $this->tenant->isPlatform() || $this->tenant->key()->storedId() !== $schoolId) {
            throw new LogicException('Чтение уроков требует совпадающий школьный контекст и валидный интервал.');
        }
        TenantKey::assertColumn($this->tenant, $schoolId);
    }
}
