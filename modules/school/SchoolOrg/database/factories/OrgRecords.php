<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

final class OrgRecords
{
    /** @param array<string, mixed> $attributes */
    public static function school(array $attributes = []): School
    {
        return School::factory()->create($attributes);
    }

    /** @param array<string, mixed> $attributes */
    public static function year(array $attributes = []): AcademicYear
    {
        return AcademicYear::factory()->create($attributes);
    }

    /** @param array<string, mixed> $attributes */
    public static function schoolClass(array $attributes = []): SchoolClass
    {
        return SchoolClass::factory()->create($attributes);
    }

    /** @param array<string, mixed> $values */
    public static function firstOrCreateDiscipline(string $code, array $values): Discipline
    {
        return Discipline::query()->firstOrCreate(
            attributes: ['code' => $code],
            values: $values,
        );
    }
}
