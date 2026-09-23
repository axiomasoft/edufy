<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VidScene> */
final class VidSceneFactory extends Factory
{
    protected $model = VidScene::class;

    public function definition(): array
    {
        return [
            'storyboard_id' => VidStoryboard::factory(),
            'sequence' => 1,
            'description' => fake()->paragraph(),
        ];
    }
}
