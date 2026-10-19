<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<Submission> */
final class SubmissionFactory extends Factory
{
    protected $model = Submission::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'assignment_id' => Assignment::factory(), 'student_id' => (string) Str::uuid7(), 'attempt' => 1, 'status' => 'assigned', 'submitted_at' => null, 'content_text' => null, 'answers' => null, 'ai_task_id' => null, 'ai_feedback' => null, 'ai_suggested_value' => null, 'ai_confidence' => null, 'teacher_feedback' => null, 'reviewed_by' => null, 'reviewed_at' => null, 'mark_id' => null];
    }
}
