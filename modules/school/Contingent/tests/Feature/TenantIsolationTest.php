<?php

declare(strict_types=1);

use Contingent\Domain\Models\EnrollmentLeave;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentTransfer;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\Consent;
use Identity\Domain\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\Building;
use SchoolOrg\Domain\Models\CalendarDay;
use SchoolOrg\Domain\Models\Room;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use Tests\Support\EnrollmentFixture;

it('isolates all eleven school_id carriers plus three related school carriers for reads and writes', function (): void {
    $tenant = app(TenantContext::class);
    $schools = [School::factory()->create()->id, School::factory()->create()->id];
    $actor = User::factory()->create();
    $student = User::factory()->create();
    $rows = [];
    foreach ($schools as $school) {
        $tenant->runFor(new TenantKey('school', $school), function () use ($school, $actor, $student, &$rows): void {
            $year = AcademicYear::factory()->create(['school_id' => $school]);
            $term = AcademicTerm::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id]);
            $building = Building::factory()->create(['school_id' => $school]);
            $room = Room::factory()->create(['school_id' => $school, 'building_id' => $building->id]);
            $staff = SchoolStaff::factory()->create(['school_id' => $school, 'user_id' => $actor->id, 'position' => 'teacher']);
            $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id, 'room_id' => $room->id, 'homeroom_staff_id' => $staff->id]);
            // This scenario verifies tenant carriers, not schedule recalculation. The
            // synchronous queue flushes scoped bindings after CalendarDay::saved.
            $day = CalendarDay::factory()->createQuietly(['school_id' => $school, 'academic_year_id' => $year->id, 'class_id' => $class->id]);
            $enrollment = SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => $student->id]);
            $classEnrollment = StudentEnrollment::factory()->create(['school_id' => $school, 'class_id' => $class->id, 'student_id' => $student->id]);
            $consent = Consent::factory()->create(['school_id' => $school, 'parent_id' => $actor->id, 'student_id' => $student->id]);
            $event = SchoolEvent::factory()->create(['school_id' => $school, 'organizer_id' => $actor->id]);
            $participant = SchoolEventParticipant::factory()->create(['event_id' => $event->id, 'user_id' => $actor->id]);
            $leave = EnrollmentLeave::factory()->create(['enrollment_id' => $enrollment->id, 'created_by' => $actor->id]);
            $transfer = StudentTransfer::factory()->create(['from_school_id' => $school, 'student_id' => $student->id, 'initiated_by' => $actor->id]);
            foreach ([$year, $term, $building, $room, $class, $day, $staff, $enrollment, $classEnrollment, $consent, $event, $participant, $leave, $transfer] as $row) {
                $rows[$school][$row::class] = $row;
            }
        });
    }
    expect($rows[$schools[0]])->toHaveCount(14);
    foreach ($schools as $index => $school) {
        $other = $schools[1 - $index];
        $tenant->runFor(new TenantKey('school', $school), function () use ($school, $other, $rows): void {
            foreach ($rows[$school] as $class => $row) {
                expect($class::query()->pluck('id')->all())->toBe([$row->id]);
                expect($class::query()->whereKey($rows[$other][$class]->id)->exists())->toBeFalse();
                expect(EnrollmentFixture::run(fn () => $class::query()->whereKey($rows[$other][$class]->id)->update(['id' => $rows[$other][$class]->id])))->toBe(0);
            }
            foreach ($rows[$other] as $row) {
                expect(fn () => $row->save())->toThrow(LogicException::class);
                expect(fn () => $row->delete())->toThrow(LogicException::class);
                if (in_array($row::class, [EnrollmentLeave::class, SchoolEventParticipant::class, StudentTransfer::class], true)) {
                    $row->updated_at = '2026-08-01 00:00:00';
                    expect(fn () => $row->saveQuietly())->toThrow(LogicException::class);
                    expect(fn () => $row->deleteQuietly())->toThrow(LogicException::class);
                }
            }
            expect(fn () => StudentTransfer::query()->whereRaw('1 = 1 OR 1 = 1')->get())->toThrow(LogicException::class);
            foreach ($rows[$school] as $row) {
                $table = $row->getTable();
                expect(fn () => DB::table($table)->get())->toThrow(LogicException::class);
            }
        });
    }
    foreach ($rows[$schools[0]] as $class => $row) {
        expect(fn () => $class::query()->count())->toThrow(LogicException::class);
        expect(fn () => $row->save())->toThrow(LogicException::class);
    }
});
it('refuses cross-school parent reassignment and bulk insertion on related records', function (): void {
    $tenant = app(TenantContext::class);
    $a = School::factory()->create()->id;
    $b = School::factory()->create()->id;
    $actor = User::factory()->create();
    $student = User::factory()->create();
    $ids = [];
    foreach ([$a, $b] as $school) {
        $ids[$school] = $tenant->runFor(new TenantKey('school', $school), fn () => SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => $student->id])->id);
    }
    $tenant->runFor(new TenantKey('school', $a), function () use ($a, $b, $ids, $actor): void {
        $leave = EnrollmentLeave::factory()->create(['enrollment_id' => $ids[$a], 'created_by' => $actor->id]);
        expect(fn () => EnrollmentLeave::query()->whereKey($leave->id)->update(['enrollment_id' => $ids[$b]]))->toThrow(LogicException::class);
        expect(fn () => EnrollmentLeave::query()->insert(['id' => (string) Str::uuid(), 'enrollment_id' => $ids[$b], 'created_by' => $actor->id, 'starts_at' => '2026-09-01']))->toThrow(LogicException::class);
    });
});
