<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Tests\Support\EnrollmentFixture;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in(__DIR__);

function invariantSchool(): School
{
    return School::factory()->create();
}

/** @return array{School, SchoolClass} */
function invariantSchoolAndClass(): array
{
    $school = invariantSchool();

    return [$school, invariantClassInSchool($school)];
}

function invariantClassInSchool(School $school): SchoolClass
{
    return app(TenantContext::class)->runForSchool(
        schoolId: invariantModelKey($school),
        operation: function () use ($school): SchoolClass {
            $year = AcademicYear::factory()->create([
                'school_id' => invariantModelKey($school),
                'name' => fake()->unique()->bothify('20##/20##'),
            ]);

            return SchoolClass::factory()->create([
                'school_id' => invariantModelKey($school),
                'academic_year_id' => invariantModelKey($year),
                'name' => fake()->unique()->bothify('7?'),
            ]);
        },
    );
}

function invariantRunAsPlatform(callable $operation): mixed
{
    return app(TenantContext::class)->runPlatform(operation: $operation);
}

function invariantRunForSchool(School $school, callable $operation): mixed
{
    return app(TenantContext::class)->runForSchool(
        schoolId: invariantModelKey($school),
        // Проверки PostgreSQL-ограничений намеренно строят исторические/нарушенные строки.
        operation: fn () => EnrollmentFixture::run($operation),
    );
}

function invariantExpectQueryException(callable $operation): void
{
    expect(fn () => DB::transaction(fn (): mixed => $operation()))->toThrow(QueryException::class);
}

function invariantModelKey(Model $model): string
{
    $key = $model->getKey();

    if (! is_string($key)) {
        throw new LogicException('Invariant fixtures must persist UUID keys.');
    }

    return $key;
}
