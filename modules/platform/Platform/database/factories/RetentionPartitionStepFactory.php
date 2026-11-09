<?php

declare(strict_types=1);

namespace Platform\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Platform\Domain\Models\RetentionPartitionStep;

/** @extends Factory<RetentionPartitionStep> */
final class RetentionPartitionStepFactory extends Factory
{
    protected $model = RetentionPartitionStep::class;

    public function definition(): array
    {
        return ['parent_table' => 'notifications', 'partition_name' => 'notifications_'.$this->faker->unique()->lexify('????????'), 'relation_oid' => $this->faker->numberBetween(1, 100000), 'lower_bound' => '2020-01-01', 'upper_bound' => '2020-02-01', 'status' => 'attached'];
    }
}
