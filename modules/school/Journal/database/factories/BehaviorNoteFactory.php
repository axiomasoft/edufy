<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Journal\Domain\Models\BehaviorNote;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<BehaviorNote> */
final class BehaviorNoteFactory extends Factory
{
    protected $model = BehaviorNote::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'student_id' => (string) Str::uuid7(), 'class_session_id' => null, 'author_id' => (string) Str::uuid7(), 'kind' => 'observation', 'severity' => null, 'text' => 'Observed participation.', 'is_visible_to_parent' => true, 'ai_task_id' => null];
    }
}
