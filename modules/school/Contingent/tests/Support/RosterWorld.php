<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

/** Actual owning rows on guarded PG; no real children or production authority/policy fixture. */
final readonly class RosterWorld
{
    public function __construct(public ClassTermContext $context) {}

    public static function create(): self
    {
        $school = School::factory()->create(['timezone' => 'Europe/Astrakhan']);

        return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): self {
            $year = AcademicYear::factory()->create(['school_id' => $school->id, 'name' => '2025/2026',
                'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31', 'is_current' => false]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
            $term = AcademicTerm::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id,
                'starts_on' => '2025-09-01', 'ends_on' => '2025-10-31']);
            $selected = new ClassTermSelection($school->id, $class->id, $year->id, $term->id);

            return new self(app(ClassTermContextReader::class)->read($selected));
        });
    }

    public function tenant(callable $work): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->context->selection->schoolId), $work);
    }

    public function schoolEpisode(string $student, string $from = '2025-08-01', ?string $left = null): SchoolEnrollment
    {
        return $this->tenant(fn () => SchoolEnrollment::factory()->create(['student_id' => $student,
            'school_id' => $this->context->selection->schoolId, 'enrolled_at' => $from, 'left_at' => $left,
            'status' => $left === null ? 'active' : 'left']));
    }

    public function classEpisode(string $student, string $from = '2025-09-01', ?string $left = null, ?string $class = null): StudentEnrollment
    {
        return $this->tenant(fn () => StudentEnrollment::factory()->create(['student_id' => $student,
            'school_id' => $this->context->selection->schoolId, 'class_id' => $class ?? $this->context->selection->classId,
            'enrolled_at' => $from, 'left_at' => $left, 'is_active' => $left === null]));
    }

    public function otherClass(): string
    {
        return $this->tenant(fn () => SchoolClass::factory()->create(['school_id' => $this->context->selection->schoolId,
            'academic_year_id' => $this->context->selection->academicYearId])->id);
    }
}
