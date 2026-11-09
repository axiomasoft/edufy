<?php

declare(strict_types=1);

namespace Social\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Social\Domain\Models\ClassSurface;

/** @extends Factory<ClassSurface> */
final class ClassSurfaceFactory extends Factory
{
    protected $model = ClassSurface::class;

    public function definition(): array
    {
        return [];
    }
}
