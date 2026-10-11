<?php

declare(strict_types=1);

namespace Contingent\Tests\Support\Scenarios;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use SchoolOrg\Tests\Support\CanonicalAccount as User;
use SchoolOrg\Tests\Support\SchoolContextResolver;
use Throwable;

/**
 * C1.1: moved from the root tests/Support into the owning Contingent module. The school stores country/region as
 * Government reference ids (no cross-service rows), so the world carries GeoReference values instead of Government
 * models, and accounts are canonical Identity references (CanonicalAccount).
 */
final class TransferWorld
{
    public const FROZEN_AT = '2026-09-15 09:00:00';

    public const TIMEZONE = 'Europe/Moscow';

    public const RANDOM_SEED = 230923;

    public const PLATFORM_ADMIN_ID = '80000000-0000-5000-8000-000000000001';

    public const STUDENT_ID = '80000000-0000-5000-8000-000000000002';

    public const SCHOOL_IDS = [
        'A' => '10000000-0000-5000-8000-00000000000a',
        'B' => '10000000-0000-5000-8000-00000000000b',
        'C' => '10000000-0000-5000-8000-00000000000c',
    ];

    public const ACTOR_IDS = [
        'A' => '20000000-0000-5000-8000-00000000000a',
        'B' => '20000000-0000-5000-8000-00000000000b',
        'C' => '20000000-0000-5000-8000-00000000000c',
    ];

    public const SCHOOL_ENROLLMENT_IDS = [
        'A' => '60000000-0000-5000-8000-00000000000a',
        'C' => '60000000-0000-5000-8000-00000000000c',
    ];

    public const CLASS_ENROLLMENT_IDS = [
        'A' => '70000000-0000-5000-8000-00000000000a',
        'C' => '70000000-0000-5000-8000-00000000000c',
    ];

    private const SCHOOL_KEYS = ['A', 'B', 'C'];

    private const COUNTRY_ID = '90000000-0000-5000-8000-0000000000a0';

    private const PRIMARY_REGION_ID = '90000000-0000-5000-8000-00000000000a';

    private const OTHER_REGION_ID = '90000000-0000-5000-8000-00000000000c';

    /**
     * @param  array<string, TransferSchoolContext>  $schools
     * @param  array<string, string>  $schoolIds
     * @param  array<string, string>  $actorIds
     * @param  array<string, string>  $schoolEnrollmentIds
     * @param  array<string, string>  $classEnrollmentIds
     */
    private function __construct(
        public GeoReference $country,
        public GeoReference $primaryRegion,
        public GeoReference $otherRegion,
        public User $platformAdmin,
        public User $student,
        public array $schools,
        public array $schoolIds,
        public array $actorIds,
        public array $schoolEnrollmentIds,
        public array $classEnrollmentIds,
        public CarbonImmutable $frozenAt,
    ) {}

    public static function withSchools(string ...$schoolKeys): self
    {
        $schoolKeys = array_values($schoolKeys);
        self::assertSchoolKeys($schoolKeys);
        fake()->seed(self::RANDOM_SEED);

        $frozenAt = CarbonImmutable::parse(self::FROZEN_AT, self::TIMEZONE);
        CarbonImmutable::setTestNow($frozenAt);
        Carbon::setTestNow($frozenAt);

        return DB::transaction(fn (): self => self::create($schoolKeys, $frozenAt));
    }

    public function school(string $key): TransferSchoolContext
    {
        if (! isset($this->schools[$key])) {
            throw new InvalidArgumentException("Unknown transfer-world school {$key}.");
        }

        return $this->schools[$key];
    }

    /** @param array<int, string> $schoolKeys */
    private static function create(array $schoolKeys, CarbonImmutable $frozenAt): self
    {
        $country = new GeoReference(id: self::COUNTRY_ID, code: 'RU', name: 'Россия', country_id: null);
        $primaryRegion = new GeoReference(id: self::PRIMARY_REGION_ID, code: 'RU-MOW', name: 'Москва', country_id: $country->id);
        $otherRegion = new GeoReference(id: self::OTHER_REGION_ID, code: 'RU-SPE', name: 'Санкт-Петербург', country_id: $country->id);
        $platformAdmin = User::factory()->create([
            'id' => self::PLATFORM_ADMIN_ID,
            'name' => 'Transfer Platform Admin',
            'email' => 'transfer-platform-admin@example.test',
            'is_platform_admin' => true,
            'locale' => 'ru',
        ]);
        $student = User::factory()->create([
            'id' => self::STUDENT_ID,
            'name' => 'Transfer Student',
            'email' => 'transfer-student@example.test',
            'is_platform_admin' => false,
            'locale' => 'ru',
        ]);

        $created = [];
        foreach ($schoolKeys as $key) {
            $region = $key === 'C' ? $otherRegion : $primaryRegion;
            $created[$key] = self::createSchoolContext($key, $country, $region);
        }

        $schools = [];
        foreach (self::SCHOOL_KEYS as $key) {
            $schools[$key] = $created[$key];
        }

        self::createEnrollment($schools['A'], $student, '2026-09-01');
        self::createEnrollment($schools['C'], $student, '2026-09-01');

        return new self(
            country: $country,
            primaryRegion: $primaryRegion,
            otherRegion: $otherRegion,
            platformAdmin: $platformAdmin,
            student: $student,
            schools: $schools,
            schoolIds: self::SCHOOL_IDS,
            actorIds: self::ACTOR_IDS,
            schoolEnrollmentIds: self::SCHOOL_ENROLLMENT_IDS,
            classEnrollmentIds: self::CLASS_ENROLLMENT_IDS,
            frozenAt: $frozenAt,
        );
    }

    private static function createSchoolContext(string $key, GeoReference $country, GeoReference $region): TransferSchoolContext
    {
        $lowerKey = strtolower($key);
        $school = School::factory()->create([
            'id' => self::SCHOOL_IDS[$key],
            'name' => "Transfer School {$key}",
            'country_id' => $country->id,
            'region_id' => $region->id,
            'city' => $region->name,
            'address' => "Transfer street {$key}",
            'inn' => '77000000000'.(string) (array_search($key, self::SCHOOL_KEYS, true) + 1),
            'contact_email' => "transfer-school-{$lowerKey}@example.test",
            'contact_phone' => '+7000000000'.(string) (array_search($key, self::SCHOOL_KEYS, true) + 1),
            'timezone' => self::TIMEZONE,
            'settings' => null,
            'public_slug' => "transfer-world-{$lowerKey}",
            'plan' => 'pilot',
            'is_active' => true,
            'onboarded_at' => self::FROZEN_AT,
        ]);
        $actor = User::factory()->create([
            'id' => self::ACTOR_IDS[$key],
            'name' => "Transfer School {$key} Admin",
            'email' => "transfer-school-{$lowerKey}-admin@example.test",
            'is_platform_admin' => false,
            'locale' => 'ru',
        ]);

        return app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($key, $school, $region, $actor): TransferSchoolContext {
            SchoolStaff::factory()->create([
                'id' => '30000000-0000-5000-8000-00000000000'.strtolower($key),
                'school_id' => $school->id,
                'user_id' => $actor->id,
                'position' => 'admin',
                'hired_at' => '2026-09-01',
                'is_active' => true,
            ]);
            $academicYear = AcademicYear::factory()->create([
                'id' => '40000000-0000-5000-8000-00000000000'.strtolower($key),
                'school_id' => $school->id,
                'name' => '2026/2027',
                'starts_on' => '2026-09-01',
                'ends_on' => '2027-05-31',
                'is_current' => true,
            ]);
            $class = SchoolClass::factory()->create([
                'id' => '50000000-0000-5000-8000-00000000000'.strtolower($key),
                'school_id' => $school->id,
                'name' => '7A',
                'grade' => 7,
                'academic_year_id' => $academicYear->id,
                'room_id' => null,
                'is_active' => true,
            ]);

            return new TransferSchoolContext(
                key: $key,
                region: $region,
                school: $school,
                academicYear: $academicYear,
                class: $class,
                actor: $actor,
            );
        });
    }

    private static function createEnrollment(TransferSchoolContext $context, User $student, string $enrolledAt): void
    {
        $context->run(function () use ($context, $student, $enrolledAt): void {
            SchoolEnrollment::factory()->create([
                'id' => self::SCHOOL_ENROLLMENT_IDS[$context->key],
                'student_id' => $student->id,
                'school_id' => $context->school->id,
                'status' => 'active',
                'education_form' => 'full_time',
                'entry_basis' => 'initial',
                'enrolled_at' => $enrolledAt,
            ]);
            StudentEnrollment::factory()->create([
                'id' => self::CLASS_ENROLLMENT_IDS[$context->key],
                'student_id' => $student->id,
                'class_id' => $context->class->id,
                'school_id' => $context->school->id,
                'enrolled_at' => $enrolledAt,
                'is_active' => true,
            ]);
        });
    }

    /** @param array<int, string> $schoolKeys */
    private static function assertSchoolKeys(array $schoolKeys): void
    {
        $normalized = $schoolKeys;
        sort($normalized);

        if ($normalized !== self::SCHOOL_KEYS) {
            throw new InvalidArgumentException('TransferWorld requires each of A, B and C exactly once.');
        }
    }
}

final class TransferSchoolContext
{
    public function __construct(
        public string $key,
        public GeoReference $region,
        public School $school,
        public AcademicYear $academicYear,
        public SchoolClass $class,
        public User $actor,
    ) {}

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     *
     * @throws Throwable
     */
    public function run(callable $operation): mixed
    {
        /** @var T $result */
        $result = app(SchoolContextResolver::class)->runForSchool(
            userId: $this->actor->id,
            schoolId: $this->school->id,
            operation: $operation,
        );

        return $result;
    }
}

/** C1.1: a Government country/region reference as the school stores it (id plus display data). */
final class GeoReference
{
    public function __construct(
        public string $id,
        public string $code,
        public string $name,
        public ?string $country_id,
    ) {}
}
