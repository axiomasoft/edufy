<?php

declare(strict_types=1);

namespace Marketplace\Database\Factories;

use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Factories\Factory;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;

/** @extends Factory<MktAuthorProfile> */
final class MktAuthorProfileFactory extends Factory
{
    protected $model = MktAuthorProfile::class;

    public function definition(): array
    {
        return [
            'user_id' => (string) Str::uuid7(),
            'status' => MktAuthorStatus::Verified->value,
            'display_name' => fake()->name(),
            'bio' => fake()->optional()->paragraph(),
        ];
    }
}
