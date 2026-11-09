<?php

declare(strict_types=1);

namespace Journal\Tests\Feature\Reporting;

use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\ClassSession;
use Journal\Tests\Support\SessionAdmissionFixture;
use Journal\Tests\Support\SessionInventoryWorld;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolOrg\Contracts\AttendanceMaterializationClosureUnavailable;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\JournalAttendanceMaterializationClosureReader;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\SchoolPolicy;
use SchoolOrg\Tests\Support\SyntheticAttendanceSourceFrontierWitness;
use Timetable\Domain\Models\BellSchedule;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

final class AttendanceMaterializationClosureTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const ACTOR = '019a0000-0000-7000-8000-000000000099';

    private SessionInventoryWorld $world;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        SchoolPolicy::forEverySchool();
        $this->world = SessionInventoryWorld::create();
        app()->instance(AttendanceSessionReadAdmission::class, new SessionAdmissionFixture);
    }

    public function test_unmaterialized_timetable_slots_and_unresolved_planned_sessions_block_closure_until_resolved(): void
    {
        [$subject, $period, $entry] = $this->seedSingleMondaySchedule();
        $cut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut($cut, $this->world->context);
        app()->instance(AttendanceSourceFrontierContract::class, $witness);

        // No sessions materialized yet for Mondays in [2025-09-01, 2025-10-31] => unmaterialized slots present
        $unmaterialized = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
        self::assertFalse($unmaterialized->isClosed());
        self::assertNotEmpty($unmaterialized->unmaterializedSlots);
        self::assertContains('timetable_slot_unmaterialized', $unmaterialized->gaps);

        // Materialize all Monday slots, leaving one as 'planned' => unresolved_planned_sessions_present
        $sessions = [];
        foreach ($unmaterialized->unmaterializedSlots as $idx => $slot) {
            $sessions[] = $this->world->session($subject, [
                'date' => $slot['date'],
                'period_id' => $period->id,
                'timetable_entry_id' => $entry->id,
                'status' => $idx === 0 ? 'planned' : 'held',
                'delivery_mode' => 'onsite',
            ]);
        }
        $witness->attestedCut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $withPlanned = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
        self::assertFalse($withPlanned->isClosed());
        self::assertSame(1, $withPlanned->unresolvedPlannedSessions);
        self::assertContains('unresolved_planned_sessions_present', $withPlanned->gaps);

        // Resolve the planned session to 'cancelled' => materialization closure is complete!
        $this->world->tenant(fn () => ClassSession::query()->whereKey($sessions[0]->id)->update(['status' => 'cancelled']));
        $witness->attestedCut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());
        $closed = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->readQualified($this->world->context, self::ACTOR));
        self::assertTrue($closed->isClosed());
        self::assertSame(0, $closed->unresolvedPlannedSessions);
        self::assertSame(1, $closed->cancelledSessions);
        self::assertSame(count($sessions) - 1, $closed->heldSessions);
    }

    public function test_timetable_cancellation_or_delivery_mode_drift_and_attendance_on_non_held_session_fail_closed(): void
    {
        [$subject, $period, $entry, $teacherId] = $this->seedSingleMondaySchedule();
        $initial = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
        $sessions = [];
        foreach ($initial->unmaterializedSlots as $slot) {
            $sessions[$slot['date']] = $this->world->session($subject, [
                'date' => $slot['date'],
                'period_id' => $period->id,
                'timetable_entry_id' => $entry->id,
                'status' => 'held',
                'delivery_mode' => 'onsite',
            ]);
        }

        // Timetable cancels 2025-09-01, but Journal session is still 'held' => stale session drift
        $change = $this->world->tenant(fn () => LessonChange::factory()->create([
            'school_id' => $this->world->context->selection->schoolId,
            'timetable_entry_id' => $entry->id,
            'date' => '2025-09-01',
            'change_type' => 'cancelled',
            'created_by' => $teacherId,
        ]));
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut(
            $this->world->tenant(fn () => app(ReportingCapture::class)->capture()),
            $this->world->context,
        );
        app()->instance(AttendanceSourceFrontierContract::class, $witness);

        $drifted = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
        self::assertFalse($drifted->isClosed());
        self::assertNotEmpty($drifted->staleSessions);
        self::assertContains('timetable_journal_materialization_drift', $drifted->gaps);

        // Update Journal session on 2025-09-01 to 'cancelled', then attach an attendance mark to that cancelled session => refused!
        $this->world->tenant(function () use ($sessions): void {
            ClassSession::query()->whereKey($sessions['2025-09-01']->id)->update(['status' => 'cancelled']);
            Attendance::factory()->create([
                'school_id' => $this->world->context->selection->schoolId,
                'class_session_id' => $sessions['2025-09-01']->id,
                'student_id' => (string) Str::uuid(),
                'date' => '2025-09-01',
                'status' => 'present',
            ]);
        });
        $witness->attestedCut = $this->world->tenant(fn () => app(ReportingCapture::class)->capture());

        $this->expectException(AttendanceMaterializationClosureUnavailable::class);
        $this->expectExceptionMessage('attendance_on_non_held_session');
        $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
    }

    public static function closureMutations(): array
    {
        return [['session_correct'], ['session_delete'], ['lesson_change']];
    }

    #[DataProvider('closureMutations')]
    public function test_corrections_and_deletions_invalidate_closure_revision(string $mutation): void
    {
        [$subject, $period, $entry, $teacherId] = $this->seedSingleMondaySchedule();
        $initial = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
        $sessions = [];
        foreach ($initial->unmaterializedSlots as $slot) {
            $sessions[] = $this->world->session($subject, [
                'date' => $slot['date'],
                'period_id' => $period->id,
                'timetable_entry_id' => $entry->id,
                'status' => 'held',
                'delivery_mode' => 'onsite',
            ]);
        }
        $witness = SyntheticAttendanceSourceFrontierWitness::forCut(
            $this->world->tenant(fn () => app(ReportingCapture::class)->capture()),
            $this->world->context,
        );
        app()->instance(AttendanceSourceFrontierContract::class, $witness);

        $closed = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->readQualified($this->world->context, self::ACTOR));
        self::assertTrue($closed->isClosed());

        $this->world->tenant(function () use ($mutation, $sessions, $entry, $teacherId): void {
            match ($mutation) {
                'session_correct' => ClassSession::withoutTimestamps(fn () => ClassSession::query()->whereKey($sessions[0]->id)->update(['status' => 'cancelled'])),
                'session_delete' => ClassSession::query()->whereKey($sessions[0]->id)->delete(),
                'lesson_change' => LessonChange::factory()->create([
                    'school_id' => $this->world->context->selection->schoolId,
                    'timetable_entry_id' => $entry->id,
                    'date' => $sessions[0]->date->toDateString(),
                    'change_type' => 'cancelled',
                    'created_by' => $teacherId,
                ]),
            };
        });

        $after = $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR));
        self::assertNotSame($closed->revision, $after->revision);

        $this->expectException(AttendanceMaterializationClosureUnavailable::class);
        $this->world->tenant(fn () => app(JournalAttendanceMaterializationClosureReader::class)->observe($this->world->context, self::ACTOR, $closed->revision));
    }

    /**
     * @return array{0: ClassSubject, 1: Period, 2: TimetableEntry, 3: string}
     */
    private function seedSingleMondaySchedule(): array
    {
        return $this->world->tenant(function (): array {
            $schoolId = $this->world->context->selection->schoolId;
            $teacher = User::factory()->create();
            $subject = $this->world->subject();
            $schedule = BellSchedule::factory()->create(['school_id' => $schoolId]);
            $period = Period::factory()->create(['school_id' => $schoolId, 'bell_schedule_id' => $schedule->id]);
            $entry = TimetableEntry::factory()->create([
                'school_id' => $schoolId,
                'class_id' => $this->world->context->selection->classId,
                'group_id' => null,
                'class_subject_id' => $subject->id,
                'period_id' => $period->id,
                'room_id' => null,
                'weekday' => 1,
                'week_parity' => 'any',
                'valid_from' => '2025-09-01',
                'valid_to' => '2025-09-15',
            ]);

            return [$subject, $period, $entry, $teacher->id];
        });
    }
}
