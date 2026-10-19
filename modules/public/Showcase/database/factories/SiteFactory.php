<?php

declare(strict_types=1);

namespace Showcase\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Showcase\Domain\Models\Site;

/** @extends Factory<Site> */
final class SiteFactory extends Factory
{
    protected $model = Site::class;

    public function definition(): array
    {
        return [
            'school_id' => (string) Str::uuid7(),
            'slug' => 'school-a',
            'title' => 'School A',
        ];
    }
}
