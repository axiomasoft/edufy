<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentTransfer;
use Database\Seeders\DatabaseSeeder;
use Identity\Application\Authorization\SchoolContextException;
use Identity\Contracts\SchoolContextResolver;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\SchoolClass;
use Tests\Support\Scenarios\TransferWorld;

beforeEach(function (): void {
    $this->seed(DatabaseSeeder::class);
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

it('builds deterministic transfer prerequisites without performing a transfer', function (array $schoolOrder): void {
    $world = TransferWorld::withSchools(...$schoolOrder);

    expect($world->schoolIds)->toBe(TransferWorld::SCHOOL_IDS)
        ->and($world->actorIds)->toBe(TransferWorld::ACTOR_IDS)
        ->and($world->schoolEnrollmentIds)->toBe(TransferWorld::SCHOOL_ENROLLMENT_IDS)
        ->and($world->classEnrollmentIds)->toBe(TransferWorld::CLASS_ENROLLMENT_IDS)
        ->and($world->platformAdmin->id)->toBe(TransferWorld::PLATFORM_ADMIN_ID)
        ->and($world->platformAdmin->is_platform_admin)->toBeTrue()
        ->and($world->student->id)->toBe(TransferWorld::STUDENT_ID)
        ->and($world->frozenAt->format('Y-m-d H:i:s e'))->toBe('2026-09-15 09:00:00 Europe/Moscow')
        ->and(CarbonImmutable::now()->equalTo($world->frozenAt))->toBeTrue();

    expect($world->school('A')->region->id)->toBe($world->primaryRegion->id)
        ->and($world->school('B')->region->id)->toBe($world->primaryRegion->id)
        ->and($world->school('C')->region->id)->toBe($world->otherRegion->id)
        ->and($world->otherRegion->country_id)->toBe($world->country->id)
        ->and($world->otherRegion->id)->not->toBe($world->primaryRegion->id);

    foreach (['A', 'B', 'C'] as $key) {
        $context = $world->school($key);
        $context->run(function () use ($context): void {
            expect(SchoolStaff::query()->where('user_id', $context->actor->id)->count())->toBe(1)
                ->and(AcademicYear::query()->whereKey($context->academicYear->id)->count())->toBe(1)
                ->and(SchoolClass::query()->whereKey($context->class->id)->count())->toBe(1)
                ->and(StudentTransfer::query()->count())->toBe(0)
                ->and(DomainEventOutbox::query()->where('name', 'like', 'contingent.transfer.%')->count())->toBe(0);
        });
    }

    foreach (['A', 'C'] as $key) {
        $world->school($key)->run(function () use ($key, $world): void {
            expect(SchoolEnrollment::query()->findOrFail($world->schoolEnrollmentIds[$key])->status->value)->toBe('active')
                ->and(StudentEnrollment::query()->findOrFail($world->classEnrollmentIds[$key])->is_active)->toBeTrue();
        });
    }

    $world->school('B')->run(function () use ($world): void {
        expect(SchoolEnrollment::query()->where('student_id', $world->student->id)->count())->toBe(0)
            ->and(StudentEnrollment::query()->where('student_id', $world->student->id)->count())->toBe(0);
    });
    $resolver = app(SchoolContextResolver::class);
    $foreignSchools = $resolver->availableSchools($world->actorIds['C']);
    sort($foreignSchools);
    expect($foreignSchools)->toBe([$world->schoolIds['C']]);
    expect(fn () => $resolver->runForSchool(
        userId: $world->actorIds['C'],
        schoolId: $world->schoolIds['A'],
        operation: fn (): null => null,
    ))->toThrow(SchoolContextException::class, 'school-membership-required');
})->with([
    'A then B then C' => [['A', 'B', 'C']],
    'C then B then A' => [['C', 'B', 'A']],
]);
