<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\GradeScale;
use Journal\Domain\Models\Mark;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<Mark> */
final class MarkFactory extends Factory
{
    protected $model = Mark::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'student_id' => User::factory(), 'class_subject_id' => ClassSubject::factory(), 'class_session_id' => null, 'assignment_id' => null, 'submission_id' => null, 'term_id' => null, 'academic_year_id' => null, 'mark_kind' => 'current', 'value' => '5', 'numeric_value' => 5, 'scale_id' => GradeScale::factory(), 'category_id' => null, 'weight' => 1, 'comment' => null, 'graded_by' => User::factory(), 'source' => 'manual', 'ai_task_id' => null, 'corrects_mark_id' => null];
    }
}
