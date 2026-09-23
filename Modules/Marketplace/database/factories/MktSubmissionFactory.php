<?php

declare(strict_types=1);

namespace Marketplace\Database\Factories;

use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Marketplace\Domain\Market\Enums\MktSubmissionStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Market\Models\MktSubmission;

/** @extends Factory<MktSubmission> */
final class MktSubmissionFactory extends Factory
{
    protected $model = MktSubmission::class;

    public function definition(): array
    {
        return [
            'listing_id' => MktListing::factory(),
            'submitted_by' => User::factory(),
            'status' => MktSubmissionStatus::Submitted->value,
        ];
    }
}
