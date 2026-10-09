<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Journal\Domain\Models\AbsenceEpisode;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<AbsenceEpisode> */
final class AbsenceEpisodeFactory extends Factory
{
    protected $model = AbsenceEpisode::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'student_id' => (string) Str::uuid7(), 'starts_on' => '2026-09-01', 'ends_on' => '2026-09-14', 'reason' => 'sick', 'excuse_kind' => 'medical_certificate', 'status' => 'declared', 'declared_by' => (string) Str::uuid7()];
    }
}
