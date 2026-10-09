<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Journal\Domain\Models\Assignment;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<Assignment> */
final class AssignmentFactory extends Factory
{
    protected $model = Assignment::class;

    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'class_subject_id' => null,
            'discipline_id' => Discipline::factory(),
            'source' => 'teacher',
            'created_by' => (string) Str::uuid7(),
            'class_id' => null,
            'study_group_id' => null,
            'student_id' => (string) Str::uuid7(),
            'class_session_id' => null,
            'title' => 'Homework',
            'description' => 'Complete the assignment.',
            'topics' => null,
            'due_at' => null,
            'due_visible_to_parent' => true,
        ];
    }
}
