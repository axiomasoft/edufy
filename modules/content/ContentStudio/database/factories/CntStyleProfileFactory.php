<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Content\Models\CntStyleProfile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CntStyleProfile> */
final class CntStyleProfileFactory extends Factory
{
    protected $model = CntStyleProfile::class;

    public function definition(): array
    {
        return [
            'title' => fake()->sentence(3),
            'description' => fake()->optional()->paragraph(),
            'created_by' => (string) Str::uuid7(),
        ];
    }
}
