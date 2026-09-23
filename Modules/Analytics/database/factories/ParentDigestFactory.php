<?php

declare(strict_types=1);

namespace Analytics\Database\Factories;

use Analytics\Domain\Models\ParentDigest;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<ParentDigest> */
final class ParentDigestFactory extends Factory
{
    protected $model = ParentDigest::class;

    public function definition(): array
    {
        return [
            'parent_id' => (string) Str::uuid7(),
            'student_id' => (string) Str::uuid7(),
            'updated_at' => now('UTC'),
        ];
    }
}
