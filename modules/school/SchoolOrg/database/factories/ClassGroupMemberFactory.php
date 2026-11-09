<?php

declare(strict_types=1);

namespace SchoolOrg\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\ClassGroupMember;

/** @extends Factory<ClassGroupMember> */
final class ClassGroupMemberFactory extends Factory
{
    protected $model = ClassGroupMember::class;

    public function definition(): array
    {
        return ['school_id' => fake()->uuid(), 'group_id' => fake()->uuid(), 'student_id' => fake()->uuid(), 'joined_at' => now()->toDateString(), 'left_at' => null];
    }
}
