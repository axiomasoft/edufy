<?php

declare(strict_types=1);

use Contingent\Contracts\ClassGroupMembershipProcess;
use Contingent\Contracts\ClassTransferProcess;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\EnrollmentOrderFixture;
use SchoolOrg\Tests\Support\OutboxEvent as DomainEventOutbox;

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Feature/Enrollment/bootstrap.php';

it('SC-CLASS-001 reassigns a class and closes all prior group memberships through the named group edge', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        $target = SchoolClass::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'name' => '7B']);
        $group = ClassGroup::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'class_id' => $f['class']->id, 'kind' => 'language']);
        $membershipId = app(ClassGroupMembershipProcess::class)->assign(['group_id' => $group->id, 'student_id' => $f['student']->id, 'joined_at' => '2026-09-01'], $f['actor']->id);

        $process = app(ClassTransferProcess::class);
        $transferId = $process->request(['from_class_enrollment_id' => $active->classEnrollmentId, 'to_class_id' => $target->id], $f['actor']->id);
        $process->fire('class_transfer.approve', $transferId, [], $f['actor']->id);
        $process->fire('class_transfer.execute', $transferId, EnrollmentOrderFixture::payload(['enrolled_at' => '2026-09-15'], edge: 'class_transfer.execute', subjectId: $transferId), $f['actor']->id);

        expect(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->is_active)->toBeFalse()
            ->and(StudentEnrollment::query()->where('student_id', $f['student']->id)->where('class_id', $target->id)->where('is_active', true)->exists())->toBeTrue()
            ->and(ClassGroupMember::query()->findOrFail($membershipId)->left_at)->toEqual(Carbon::parse('2026-09-15'))
            ->and(DomainEventOutbox::query()->where('name', 'contingent.class_enrollment.reassigned')->count())->toBe(1);
    });
});

it('enforces group kind disjointness and reassigns by closing the historical row', function (): void {
    $f = enrollmentFixture();
    activateEnrollmentFixture($f, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f): void {
        $first = ClassGroup::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'class_id' => $f['class']->id, 'kind' => 'language']);
        $second = ClassGroup::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'class_id' => $f['class']->id, 'kind' => 'language']);
        $process = app(ClassGroupMembershipProcess::class);
        $membershipId = $process->assign(['group_id' => $first->id, 'student_id' => $f['student']->id, 'joined_at' => '2026-09-01'], $f['actor']->id);

        expect(fn () => $process->assign(['group_id' => $second->id, 'student_id' => $f['student']->id, 'joined_at' => '2026-09-10'], $f['actor']->id))->toThrow(LogicException::class);
        $process->reassign($membershipId, ['group_id' => $second->id, 'left_at' => '2026-09-10', 'joined_at' => '2026-09-10'], $f['actor']->id);

        expect(ClassGroupMember::query()->findOrFail($membershipId)->left_at)->toEqual(Carbon::parse('2026-09-10'))
            ->and(ClassGroupMember::query()->where('group_id', $second->id)->where('student_id', $f['student']->id)->whereNull('left_at')->exists())->toBeTrue()
            ->and(DomainEventOutbox::query()->where('name', 'contingent.class_group_membership.changed')->count())->toBe(1);
    });
});

it('keeps completed group episodes and permits a student to return to the same group', function (): void {
    $f = enrollmentFixture();
    activateEnrollmentFixture($f, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f): void {
        $group = ClassGroup::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'class_id' => $f['class']->id, 'kind' => 'language']);
        $process = app(ClassGroupMembershipProcess::class);
        $firstId = $process->assign(['group_id' => $group->id, 'student_id' => $f['student']->id, 'joined_at' => '2026-09-01'], $f['actor']->id);
        $process->unassign($firstId, ['left_at' => '2026-09-10'], $f['actor']->id);
        $secondId = $process->assign(['group_id' => $group->id, 'student_id' => $f['student']->id, 'joined_at' => '2026-09-10'], $f['actor']->id);

        expect(ClassGroupMember::query()->where('group_id', $group->id)->where('student_id', $f['student']->id)->count())->toBe(2)
            ->and(ClassGroupMember::query()->findOrFail($firstId)->left_at)->toEqual(Carbon::parse('2026-09-10'))
            ->and(ClassGroupMember::query()->findOrFail($secondId)->left_at)->toBeNull();
    });
});

it('rejects overlapping historical episodes at the database boundary', function (): void {
    $f = enrollmentFixture();
    activateEnrollmentFixture($f, enrolledAt: '2026-09-01');

    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f): void {
        $group = ClassGroup::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'class_id' => $f['class']->id, 'kind' => 'language']);
        ClassGroupMember::factory()->create(['school_id' => $f['school']->id, 'group_id' => $group->id, 'student_id' => $f['student']->id, 'joined_at' => '2026-09-01', 'left_at' => '2026-09-15']);

        expect(fn () => ClassGroupMember::factory()->create(['school_id' => $f['school']->id, 'group_id' => $group->id, 'student_id' => $f['student']->id, 'joined_at' => '2026-09-10', 'left_at' => '2026-09-20']))->toThrow(QueryException::class);
    });
});

it('cancels an unapproved class transfer without touching either class enrollment', function (): void {
    $f = enrollmentFixture();
    $active = activateEnrollmentFixture($f);

    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $active): void {
        $target = SchoolClass::factory()->create(['school_id' => $f['school']->id, 'academic_year_id' => $f['class']->academic_year_id, 'name' => '7B']);
        $process = app(ClassTransferProcess::class);
        $transferId = $process->request(['from_class_enrollment_id' => $active->classEnrollmentId, 'to_class_id' => $target->id], $f['actor']->id);
        $process->fire('class_transfer.cancel', $transferId, [], $f['actor']->id);

        expect(StudentEnrollment::query()->findOrFail($active->classEnrollmentId)->is_active)->toBeTrue();
    });
});

it('SC-CLASS-002 does not let a school B administrator operate a school A class transfer', function (): void {
    $a = enrollmentFixture();
    $active = activateEnrollmentFixture($a, enrolledAt: '2026-09-01');
    $b = enrollmentFixture(student: $a['student']);

    app(TenantContext::class)->runFor(new TenantKey('school', $a['school']->id), function () use ($a, $active, $b): void {
        $target = SchoolClass::factory()->create(['school_id' => $a['school']->id, 'academic_year_id' => $a['class']->academic_year_id, 'name' => '7B']);
        $process = app(ClassTransferProcess::class);
        $transferId = $process->request(['from_class_enrollment_id' => $active->classEnrollmentId, 'to_class_id' => $target->id], $a['actor']->id);

        expect(fn () => $process->fire('class_transfer.approve', $transferId, [], $b['actor']->id))->toThrow(LogicException::class);
    });
});
