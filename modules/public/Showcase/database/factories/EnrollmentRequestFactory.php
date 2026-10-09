<?php

declare(strict_types=1);

namespace Showcase\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Showcase\Domain\Models\EnrollmentRequest;
use Showcase\Domain\Models\Site;

/** @extends Factory<EnrollmentRequest> */
final class EnrollmentRequestFactory extends Factory
{
    protected $model = EnrollmentRequest::class;

    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'school_id' => fn (array $attributes) => self::site($attributes)->school_id,
            'parent_name' => 'Parent',
            'phone' => '+79990001122',
            'status' => 'new',
        ];
    }

    /** @param  array<mixed>  $attributes */
    private static function site(array $attributes): Site
    {
        $site = $attributes['site_id'];

        if ($site instanceof Site) {
            return $site;
        }

        $key = $site instanceof Model ? $site->getKey() : $site;

        if (! is_int($key) && ! is_string($key)) {
            throw new LogicException('The site factory key must be an integer or string.');
        }

        return Site::query()->whereKey($key)->firstOrFail();
    }
}
