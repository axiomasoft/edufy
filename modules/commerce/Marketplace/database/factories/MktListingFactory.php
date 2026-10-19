<?php

declare(strict_types=1);

namespace Marketplace\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;

/** @extends Factory<MktListing> */
final class MktListingFactory extends Factory
{
    protected $model = MktListing::class;

    public function definition(): array
    {
        return [
            'author_profile_id' => MktAuthorProfile::factory(),
            'course_id' => (string) Str::uuid7(),
            'kind' => 'recorded',
            'price' => '1990.00',
            'currency' => 'RUB',
            'status' => MktListingStatus::Draft->value,
        ];
    }
}
