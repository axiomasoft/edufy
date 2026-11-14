<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\ScheduleRecalculator;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Timetable\Contracts\LessonSchedulePolicyPort;
use Timetable\Contracts\LessonScheduleSlotReader;
use Timetable\Domain\Enums\LessonChangeType;
use Timetable\Domain\Enums\WeekParity;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed UnavailableLessonSchedulePolicy by default in TimetableServiceProvider', function (): void {
    $schoolId = (string) Str::uuid7();

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): void {
        expect(fn () => app(LessonScheduleSlotReader::class)->read('u1', 'u1', $schoolId, 'cs-1', '2026-10-15'))
            ->toThrow(CapabilityUnavailable::class);
    });
});

it('reads PG16 schedule slots with exclusive vs inclusive valid_to boundaries, adjacent entry conflict, moved origin on exclusive valid_to, and teacher substitution', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $discipline = Discipline::factory()->create(['is_active' => true]);
    $teacherA = (string) Str::uuid7();
    $teacherB = (string) Str::uuid7();
    $studentId = (string) Str::uuid7();

    $validToRule = 'exclusive';
    app()->instance(ScheduleRecalculator::class, new class implements ScheduleRecalculator
    {
        public function recalculate(string $schoolId, string $from, string $to): void {}
    });
    app()->instance(LessonSchedulePolicyPort::class, new class($validToRule) implements LessonSchedulePolicyPort
    {
        public function __construct(public string &$validToRule) {}

        public function resolveSchedulePolicy(
            string $actorId,
            string $learnerId,
            string $schoolId,
            string $classSubjectId,
            string $lessonDate,
            ?string $periodId = null,
        ): array {
            return [
                'allowed' => true,
                'valid_to_rule' => $this->validToRule,
                'timezone' => 'Europe/Moscow',
                'schedule_complete' => true,
                'reason' => null,
            ];
        }
    });

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use (
        $school,
        $discipline,
        $teacherA,
        $teacherB,
        $studentId,
        &$validToRule,
    ): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
        $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'is_active' => true]);

        $subject = ClassSubject::query()->create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'discipline_id' => $discipline->id,
            'teacher_id' => $teacherA,
            'ai_enabled' => true,
        ]);

        $bell = BellSchedule::query()->create([
            'school_id' => $school->id,
            'name' => 'Основная сетка',
            'is_default' => true,
            'is_active' => true,
        ]);

        $period = Period::query()->create([
            'school_id' => $school->id,
            'bell_schedule_id' => $bell->id,
            'number' => 2,
            'name' => '2 урок',
            'starts_at' => '09:00',
            'ends_at' => '09:45',
        ]);

        // Predecessor entry valid_to = 2026-10-15 (Thursday, weekday 4), successor valid_from = 2026-10-15:
        $predecessor = TimetableEntry::query()->create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'class_subject_id' => $subject->id,
            'period_id' => $period->id,
            'weekday' => 4,
            'week_parity' => WeekParity::Any,
            'valid_from' => '2026-09-01',
            'valid_to' => '2026-10-15',
            'teacher_id' => $teacherA,
        ]);

        $successor = TimetableEntry::query()->create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'class_subject_id' => $subject->id,
            'period_id' => $period->id,
            'weekday' => 4,
            'week_parity' => WeekParity::Any,
            'valid_from' => '2026-10-15',
            'valid_to' => null,
            'teacher_id' => $teacherA,
        ]);

        $reader = app(LessonScheduleSlotReader::class);

        // Under exclusive valid_to, predecessor is expired on 2026-10-15 and successor is active without conflict:
        $validToRule = 'exclusive';
        $exclusiveObs = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-15', $period->id);
        expect($exclusiveObs->status)->toBe('planned')
            ->and($exclusiveObs->timetableEntryId)->toBe($successor->id)
            ->and($exclusiveObs->held)->toBeFalse();

        // Under inclusive valid_to, both predecessor and successor are active on 2026-10-15 -> adjacent entry conflict!
        $validToRule = 'inclusive';
        $inclusiveObs = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-15', $period->id);
        expect($inclusiveObs->status)->toBe('conflict')
            ->and($inclusiveObs->reason)->toBe('valid_to_adjacent_entry_conflict');

        // Teacher substitution on successor entry on 2026-10-22 (Thursday):
        $validToRule = 'exclusive';
        LessonChange::query()->create([
            'school_id' => $school->id,
            'date' => '2026-10-22',
            'timetable_entry_id' => $successor->id,
            'change_type' => LessonChangeType::Substituted,
            'substitute_teacher_id' => $teacherB,
            'created_by' => $teacherA,
        ]);

        $subObs = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-22', $period->id);
        expect($subObs->status)->toBe('substituted')
            ->and($subObs->plannedTeacherId)->toBe($teacherA)
            ->and($subObs->effectiveTeacherId)->toBe($teacherB);

        // Move originating on predecessor's exclusive valid_to (2026-10-15 -> 2026-10-16) is rejected as conflict:
        LessonChange::query()->create([
            'school_id' => $school->id,
            'date' => '2026-10-15',
            'timetable_entry_id' => $predecessor->id,
            'change_type' => LessonChangeType::Moved,
            'moved_to_date' => '2026-10-16',
            'period_id' => $period->id,
            'created_by' => $teacherA,
        ]);

        $movedConflict = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-16', $period->id);
        expect($movedConflict->status)->toBe('conflict')
            ->and($movedConflict->reason)->toBe('moved_origin_on_exclusive_valid_to');

        // The real database forbids overlapping ordinary rows; keep that protection.
        expect(fn () => DB::transaction(fn () => TimetableEntry::query()->create([
            'school_id' => $school->id, 'class_id' => $class->id, 'class_subject_id' => $subject->id,
            'period_id' => $period->id, 'weekday' => 4, 'week_parity' => WeekParity::Any,
            'valid_from' => '2026-10-01', 'valid_to' => null, 'teacher_id' => $teacherB,
        ])))->toThrow(QueryException::class, 'sch_timetable_entries_no_overlap');

        // An incoming moved entry and an ordinary active entry also occupy two slots.
        $incomingChange = LessonChange::query()->create([
            'school_id' => $school->id, 'date' => '2026-10-08', 'timetable_entry_id' => $predecessor->id,
            'change_type' => LessonChangeType::Moved, 'moved_to_date' => '2026-10-29',
            'period_id' => $period->id, 'created_by' => $teacherA,
        ]);
        $incoming = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-29', $period->id);
        expect($incoming->status)->toBe('conflict')->and($incoming->reason)->toBe('overlapping_schedule_slots');

        $anotherPeriod = Period::query()->create([
            'school_id' => $school->id, 'bell_schedule_id' => $bell->id, 'number' => 3,
            'name' => '3 урок', 'starts_at' => '10:00', 'ends_at' => '10:45',
        ]);
        $incomingChange->update(['period_id' => $anotherPeriod->id]);
        $separate = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-29', $period->id);
        expect($separate->status)->toBe('planned')->and($separate->periodId)->toBe($period->id)
            ->and($separate->timetableEntryId)->toBe($successor->id);

        // A changed ordinary occurrence keeps its prior observation, but does not
        // occupy the source slot and conflict with an incoming lesson.
        $incomingChange->update(['period_id' => $period->id]);
        $outgoing = LessonChange::query()->create([
            'school_id' => $school->id, 'date' => '2026-10-29', 'timetable_entry_id' => $successor->id,
            'change_type' => LessonChangeType::Cancelled, 'created_by' => $teacherA,
        ]);
        $cancelled = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-29', $period->id);
        expect($cancelled->status)->toBe('cancelled')->and($cancelled->reason)->toBe('slot_cancelled')
            ->and($cancelled->timetableEntryId)->toBe($successor->id);

        $outgoing->update([
            'change_type' => LessonChangeType::Moved, 'moved_to_date' => '2026-11-05', 'period_id' => $anotherPeriod->id,
        ]);
        $moved = $reader->read($studentId, $studentId, $school->id, $subject->id, '2026-10-29', $period->id);
        expect($moved->status)->toBe('moved')->and($moved->reason)->toBe('slot_moved')
            ->and($moved->timetableEntryId)->toBe($successor->id)
            ->and($moved->movedToDate)->toBe('2026-11-05')->and($moved->movedToPeriodId)->toBe($anotherPeriod->id);
    });
});
