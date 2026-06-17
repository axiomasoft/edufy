<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Enums\Identity\ConsentType;
use App\Models\Identity\Consent;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Consent>
 */
class ConsentFactory extends Factory
{
    protected $model = Consent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'parent_id' => User::factory(),
            'student_id' => User::factory(),
            'type' => ConsentType::PdProcessing,
            'policy_version' => 'v1.0',
            'granted' => true,
            'granted_at' => now(),
            'revoked_at' => null,
            'ip' => fake()->ipv4(),
            'user_agent' => fake()->userAgent(),
            'evidence_hash' => hash('sha256', fake()->text()),
        ];
    }
}
