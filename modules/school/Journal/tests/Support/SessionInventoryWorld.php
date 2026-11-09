<?php

declare(strict_types=1);

namespace Journal\Tests\Support;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Journal\Domain\Models\ClassSession;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Domain\Models\AcademicTerm;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

/** Synthetic school on actual guarded PG16 owning tables. */
final readonly class SessionInventoryWorld
{
    public function __construct(public ClassTermContext $context) {}

    public static function create(): self
    {
        $school = School::factory()->create(['timezone' => 'Europe/Astrakhan']);

        return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): self {
            $year = AcademicYear::factory()->create(['school_id' => $school->id, 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31', 'name' => '2025/2026', 'is_current' => false]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
            $term = AcademicTerm::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id, 'starts_on' => '2025-09-01', 'ends_on' => '2025-10-31']);

            return new self(app(ClassTermContextReader::class)->read(new ClassTermSelection($school->id, $class->id, $year->id, $term->id)));
        });
    }

    public function tenant(callable $work): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->context->selection->schoolId), $work);
    }

    public function subject(?ClassGroup $group = null): ClassSubject
    {
        return $this->tenant(fn () => ClassSubject::factory()->create(['school_id' => $this->context->selection->schoolId,
            'discipline_id' => Discipline::factory()->create()->id, 'class_id' => $group === null ? $this->context->selection->classId : null, 'group_id' => $group?->id]));
    }

    public function group(bool $stream = false, ?string $year = null): ClassGroup
    {
        return $this->tenant(fn () => ClassGroup::factory()->create(['school_id' => $this->context->selection->schoolId,
            'academic_year_id' => $year ?? $this->context->selection->academicYearId,
            'class_id' => $stream ? null : $this->context->selection->classId, 'kind' => $stream ? 'stream' : 'language', 'is_active' => false]));
    }

    public function session(?ClassSubject $subject = null, array $values = []): ClassSession
    {
        $subject ??= $this->subject();

        return $this->tenant(fn () => ClassSession::factory()->create([...['school_id' => $this->context->selection->schoolId,
            'class_subject_id' => $subject->id, 'class_id' => $subject->class_id, 'group_id' => $subject->group_id,
            'date' => '2025-09-05', 'status' => 'held'], ...$values]));
    }
}
