<?php

declare(strict_types=1);

namespace Identity\Database\Factories;

use Identity\Domain\Models\ParentLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ParentLink> */
final class ParentLinkFactory extends Factory
{
    protected $model = ParentLink::class;

    public function definition(): array
    {
        return [
            'parent_id' => fake()->uuid(),
            'student_id' => fake()->uuid(),
            'relation' => 'parent',
            'consent_given' => false,
            'is_primary' => true,
        ];
    }
}
