<?php

declare(strict_types=1);

namespace Marketplace\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Marketplace\Domain\Market\Enums\MktLiveSessionStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktLiveSession;

/** @extends Factory<MktLiveSession> */
final class MktLiveSessionFactory extends Factory
{
    protected $model = MktLiveSession::class;

    public function definition(): array
    {
        return [
            'listing_id' => MktListing::factory(),
            'author_profile_id' => MktAuthorProfile::factory(),
            'starts_at' => now('UTC')->addDay(),
            'timezone' => 'Europe/Moscow',
            'status' => MktLiveSessionStatus::Scheduled->value,
        ];
    }

    public function forListing(MktListing $listing): static
    {
        return $this->state(fn (): array => [
            'listing_id' => $listing->id,
            'author_profile_id' => $listing->author_profile_id,
        ]);
    }
}
