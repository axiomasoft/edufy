<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Str;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassGroupMember;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

final readonly class GroupMembershipWorld
{
    public function __construct(public ClassTermContext $context) {}

    public static function create(): self
    {
        $school = School::factory()->create(['timezone' => 'Europe/Astrakhan']);

        return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): self {
            $year = AcademicYear::factory()->create(['school_id' => $school->id, 'name' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31', 'is_current' => false]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'grade' => 7]);
            $term = AcademicTerm::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id,
                'starts_on' => '2025-09-01', 'ends_on' => '2025-10-31', 'grade_from' => 5, 'grade_to' => 9]);

            return new self(app(ClassTermContextReader::class)->read(new ClassTermSelection($school->id, $class->id, $year->id, $term->id)));
        });
    }

    public function tenant(callable $work): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->context->selection->schoolId), $work);
    }

    public function group(array $change = []): ClassGroup
    {
        return $this->tenant(fn () => ClassGroup::factory()->create([
            'school_id' => $this->context->selection->schoolId, 'academic_year_id' => $this->context->selection->academicYearId,
            'class_id' => $this->context->selection->classId, ...$change]));
    }

    public function episode(ClassGroup $group, array $change = []): ClassGroupMember
    {
        // Identity canonical-reference double is supplied by the guarded school test composition.
        return $this->tenant(fn () => ClassGroupMember::query()->create([
            'school_id' => $this->context->selection->schoolId, 'group_id' => $group->id, 'student_id' => (string) Str::uuid(),
            'joined_at' => '2025-09-01', 'left_at' => null, ...$change]));
    }
}
