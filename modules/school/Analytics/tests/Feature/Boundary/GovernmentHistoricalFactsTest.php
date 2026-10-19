<?php

declare(strict_types=1);

use Analytics\Infrastructure\Government\GovernmentSchoolFactsFeedReader;
use Analytics\Infrastructure\Government\GovernmentSchoolFactsReader;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(RefreshDatabase::class);

it('counts the known enrollment and employment intervals at the requested date instead of current active flags', function (): void {
    $school = School::factory()->create()->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
        $year = AcademicYear::factory()->create(['school_id' => $school]);
        $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id, 'is_active' => false]);
        StudentEnrollment::factory()->create(['school_id' => $school, 'class_id' => $class->id,
            'enrolled_at' => '2026-09-01', 'left_at' => '2026-10-12', 'is_active' => false]);
        StudentEnrollment::factory()->create(['school_id' => $school, 'class_id' => $class->id,
            'enrolled_at' => '2026-10-11', 'is_active' => true]);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2026-09-01', 'fired_at' => '2026-10-12', 'is_active' => false]);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2026-10-11', 'is_active' => true]);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => null, 'is_active' => true]);
        $facts = app(GovernmentSchoolFactsReader::class)->dailyFacts($school, '2026-10-10');
        expect($facts['students_active_by_class'])->toBe([$class->id => 1])
            ->and($facts['classes_count'])->toBe(1)->and($facts['staff_active_count'])->toBe(1);
    });
});

it('keeps a closed annual period partial and excludes later enrollments and undated employment', function (): void {
    $school = School::factory()->create()->id;
    app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school): void {
        $year = AcademicYear::factory()->create(['school_id' => $school]);
        $class = SchoolClass::factory()->create(['school_id' => $school, 'academic_year_id' => $year->id, 'grade' => 5]);
        foreach ([['2026-09-01', '2026-10-12', false], ['2026-10-11', null, true]] as [$enrolled, $left, $active]) {
            $enrollment = SchoolEnrollment::factory()->create(['school_id' => $school, 'enrolled_at' => $enrolled, 'left_at' => $left,
                'status' => $active ? 'active' : 'left', 'exit_basis' => $active ? null : 'transfer']);
            StudentEnrollment::factory()->create(['school_id' => $school, 'student_id' => $enrollment->student_id, 'class_id' => $class->id,
                'enrolled_at' => $enrolled, 'left_at' => $left, 'is_active' => $active]);
        }
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2026-09-01', 'fired_at' => '2026-10-12',
            'is_active' => false, 'qualification_category' => 'highest', 'category_assigned_on' => '2026-10-11']);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => null, 'qualification_category' => 'first']);
        SchoolStaff::factory()->create(['school_id' => $school, 'hired_at' => '2026-10-11']);
        $feed = app(GovernmentSchoolFactsFeedReader::class);
        $counts = $feed->contingent($school, '2026-10-10', '2026-09-01');
        $report = $feed->report($school, $year->id, '2026-10-10', '2026-09-01');

        expect($counts['facts']['students_total'])->toBe(1)
            ->and($counts['facts']['students_by_grade'])->toBe([5 => 1])
            ->and($counts['facts']['admissions_count'])->toBe(1)
            ->and($counts['facts']['staff_total'])->toBe(1)
            ->and($counts['meta']['completeness'])->toBe('partial')
            ->and($report['facts']['staff_by_category']['qualification_category'])->toBe(['unknown' => 1])
            ->and($report['meta']['completeness'])->toBe('partial');
    });
});
