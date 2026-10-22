<?php

declare(strict_types=1);

namespace Clubs\Tests\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\SchoolContextResolver;

/** Native school rows and real canonical accounts for the unchanged SC-TRANSFER-014 scenario. */
final class TransferWorld
{
    public OwnerRef $student;

    public array $schoolIds = [];

    public array $actorIds = [];

    public array $schoolEnrollmentIds = [];

    private array $schools = [];

    public static function withSchools(string ...$keys): self
    {
        $world = new self;
        Carbon::setTestNow(Carbon::parse('2026-09-15 09:00:00', 'Europe/Moscow'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-15 09:00:00', 'Europe/Moscow'));
        $world->student = clubsAccount();
        foreach ($keys as $key) {
            $school = clubsSchool();
            $actor = clubsAccount();
            $world->schoolIds[$key] = $school->id;
            $world->actorIds[$key] = $actor->id;
            $world->schools[$key] = new TransferSchoolContext($school, $actor);
            app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($world, $key, $school, $actor): void {
                SchoolStaff::factory()->create(['school_id' => $school->id, 'user_id' => $actor->id, 'position' => 'admin', 'is_active' => true]);
                $year = AcademicYear::factory()->create(['school_id' => $school->id, 'starts_on' => '2026-09-01', 'ends_on' => '2027-05-31']);
                $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
                if (in_array($key, ['A', 'C'], true)) {
                    $world->schoolEnrollmentIds[$key] = SchoolEnrollment::factory()->create([
                        'school_id' => $school->id, 'student_id' => $world->student->id, 'enrolled_at' => '2026-09-01',
                    ])->id;
                    StudentEnrollment::factory()->create(['school_id' => $school->id, 'class_id' => $class->id, 'student_id' => $world->student->id, 'enrolled_at' => '2026-09-01']);
                }
            });
        }

        return $world;
    }

    public function school(string $key): TransferSchoolContext
    {
        return $this->schools[$key];
    }
}

final readonly class TransferSchoolContext
{
    public function __construct(public OwnerRef $school, public OwnerRef $actor) {}

    public function run(callable $operation): mixed
    {
        return app(SchoolContextResolver::class)->runForSchool(userId: $this->actor->id, schoolId: $this->school->id, operation: $operation);
    }
}
