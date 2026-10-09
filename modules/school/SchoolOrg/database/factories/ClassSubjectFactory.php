<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\ClassSubject;

/** @extends Factory<ClassSubject> */
final class ClassSubjectFactory extends Factory
{
    protected $model = ClassSubject::class;

    public function definition(): array
    {
        return ['school_id' => fake()->uuid(), 'class_id' => null, 'group_id' => fake()->uuid(), 'discipline_id' => fake()->uuid(), 'teacher_id' => null, 'hours_per_week' => null, 'scale_id' => null, 'ai_enabled' => true];
    }
}
