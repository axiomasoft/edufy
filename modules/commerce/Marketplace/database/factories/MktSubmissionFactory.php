<?php

declare(strict_types=1);

namespace Marketplace\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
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
            'submitted_by' => (string) Str::uuid7(),
            'status' => MktSubmissionStatus::Submitted->value,
        ];
    }
}
