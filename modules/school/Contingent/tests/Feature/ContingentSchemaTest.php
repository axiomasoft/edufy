<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;
use SchoolOrg\Tests\Support\CanonicalAccount as User;

it('persists both membership grains through their factories in the school context', function (): void {
    $school = contingentSchool();
    $student = User::factory()->create();
    $staffUser = User::factory()->create();

    app(abstract: TenantContext::class)->runFor(new TenantKey('school', contingentModelKey($school)), function () use ($school, $student, $staffUser): void {
        $year = AcademicYear::factory()->create(['school_id' => contingentModelKey($school)]);
        $class = SchoolClass::factory()->create(['school_id' => contingentModelKey($school), 'academic_year_id' => contingentModelKey($year)]);
        $staff = SchoolStaff::factory()->create(['school_id' => contingentModelKey($school), 'user_id' => contingentModelKey($staffUser)]);
        $schoolEnrollment = SchoolEnrollment::factory()->create(['school_id' => contingentModelKey($school), 'student_id' => contingentModelKey($student)]);
        $classEnrollment = StudentEnrollment::factory()->create(['school_id' => contingentModelKey($school), 'student_id' => contingentModelKey($student), 'class_id' => contingentModelKey($class)]);

        expect([$staff, $schoolEnrollment, $classEnrollment])->each->toHaveKey('id');
    });
});

it('installs the exact active-membership partial indexes', function (): void {
    $indexes = DB::table(table: 'pg_indexes')
        ->whereIn(column: 'indexname', values: [
            'idt_enrollments_student_class_active_uniq',
            'idt_enrollments_student_school_active_uniq',
            'idt_school_enrollments_active_uniq',
        ])
        ->pluck(column: 'indexdef', key: 'indexname');

    expect($indexes['idt_enrollments_student_class_active_uniq'])->toContain('WHERE (is_active = true)')
        ->and($indexes['idt_enrollments_student_school_active_uniq'])->toContain('WHERE (is_active = true)')
        ->and($indexes['idt_school_enrollments_active_uniq'])->toContain("WHERE ((status)::text = ANY ((ARRAY['active'::character varying, 'academic_leave'::character varying])::text[]))");
});

function contingentSchool(): School
{
    $type = SchoolType::factory()->create();
    $network = SchoolNetwork::factory()->create();

    return School::factory()->create(['type_id' => contingentModelKey($type), 'network_id' => contingentModelKey($network)]);
}

function contingentModelKey(Model $model): string
{
    $key = $model->getKey();

    if (! is_string($key)) {
        throw new LogicException('The Contingent fixture must persist UUID keys.');
    }

    return $key;
}
