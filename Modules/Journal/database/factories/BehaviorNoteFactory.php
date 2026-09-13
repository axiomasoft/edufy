<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\BehaviorNote;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<BehaviorNote> */
final class BehaviorNoteFactory extends Factory
{
    protected $model = BehaviorNote::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'student_id' => User::factory(), 'class_session_id' => null, 'author_id' => User::factory(), 'kind' => 'observation', 'severity' => null, 'text' => 'Observed participation.', 'is_visible_to_parent' => true, 'ai_task_id' => null];
    }
}
