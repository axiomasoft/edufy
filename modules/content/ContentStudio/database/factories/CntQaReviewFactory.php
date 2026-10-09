<?php

declare(strict_types=1);

namespace ContentStudio\Database\Factories;

use ContentStudio\Domain\Content\Enums\QaReviewVerdict;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntQaReview;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<CntQaReview> */
final class CntQaReviewFactory extends Factory
{
    protected $model = CntQaReview::class;

    public function definition(): array
    {
        return [
            'module_id' => CntModule::factory(),
            'reviewed_by' => (string) Str::uuid7(),
            'verdict' => QaReviewVerdict::Approved->value,
            'consistency_ok' => true,
            'reviewed_at' => now('UTC'),
        ];
    }
}
