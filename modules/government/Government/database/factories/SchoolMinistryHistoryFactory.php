<?php

declare(strict_types=1);

namespace Government\Database\Factories;

use Government\Domain\Models\Ministry;
use Government\Domain\Models\SchoolMinistryHistory;
use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<SchoolMinistryHistory> */
final class SchoolMinistryHistoryFactory extends Factory
{
    protected $model = SchoolMinistryHistory::class;

    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'ministry_id' => Ministry::factory(),
            'valid_from' => now('UTC')->toDateString(),
            'valid_to' => null,
            'reason' => 'initial',
            'created_by' => User::factory(),
        ];
    }
}
