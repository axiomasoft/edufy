<?php

declare(strict_types=1);

use Analytics\Infrastructure\Government\GovernmentSchoolFactsReader;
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
        $facts = app(GovernmentSchoolFactsReader::class)->dailyFacts($school, '2026-10-10');
        expect($facts['students_active_by_class'])->toBe([$class->id => 1])
            ->and($facts['classes_count'])->toBe(1)->and($facts['staff_active_count'])->toBe(1);
    });
});
