<?php

declare(strict_types=1);

namespace Showcase\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Showcase\Domain\Models\Page;

/** @extends Factory<Page> */
final class PageFactory extends Factory
{
    protected $model = Page::class;

    public function definition(): array
    {
        return [
            'site_id' => (string) Str::uuid7(),
            'slug' => 'home',
            'title' => 'Home',
            'blocks' => [],
        ];
    }
}
