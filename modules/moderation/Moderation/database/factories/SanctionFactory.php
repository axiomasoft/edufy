<?php

declare(strict_types=1);

namespace Moderation\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Moderation\Domain\Models\Sanction;

/** @extends Factory<Sanction> */
final class SanctionFactory extends Factory
{
    protected $model = Sanction::class;

    public function definition(): array
    {
        return [
            'user_id' => (string) Str::uuid7(),
            'kind' => 'warning',
            'issued_by' => (string) Str::uuid7(),
            'reason' => 'test',
            'status' => 'active',
            'starts_at' => now('UTC'),
        ];
    }
}
