<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Enums\Identity\ParentRelation;
use App\Models\Identity\ParentLink;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ParentLink>
 */
class ParentLinkFactory extends Factory
{
    protected $model = ParentLink::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'parent_id' => User::factory(),
            'student_id' => User::factory(),
            'relation' => ParentRelation::Parent,
            'consent_given' => true,
            'consent_at' => now(),
            'consent_ip' => fake()->ipv4(),
            'is_primary' => true,
        ];
    }
}
