<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Journal\Domain\Models\Mark;
use Journal\Domain\Models\MarkDispute;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<MarkDispute> */
final class MarkDisputeFactory extends Factory
{
    protected $model = MarkDispute::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'mark_id' => Mark::factory(), 'raised_by' => (string) Str::uuid7(), 'reason' => 'Please review this mark.', 'status' => 'open', 'resolved_by' => null, 'resolution' => null, 'resolved_at' => null];
    }
}
