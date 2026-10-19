<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntStyleProfile;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CntCourse> */
final class CntCourseFactory extends Factory
{
    protected $model = CntCourse::class;

    public function definition(): array
    {
        return [
            'kb_entry_id' => KbEntry::factory(),
            'discipline_id' => null,
            'title' => fake()->sentence(3),
            'style_profile_id' => CntStyleProfile::factory(),
            'status' => 'draft',
        ];
    }
}
