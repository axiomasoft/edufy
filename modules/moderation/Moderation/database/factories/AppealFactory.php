<?php

declare(strict_types=1);

namespace Moderation\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Moderation\Domain\Models\Appeal;

/** @extends Factory<Appeal> */
final class AppealFactory extends Factory
{
    protected $model = Appeal::class;

    public function definition(): array
    {
        return [
            'sanction_id' => (string) Str::uuid7(),
            'submitted_by' => (string) Str::uuid7(),
            'status' => 'submitted',
        ];
    }
}
