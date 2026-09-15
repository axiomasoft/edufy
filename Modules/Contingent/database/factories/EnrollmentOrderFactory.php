<?php

declare(strict_types=1);

namespace Contingent\Database\Factories;

use Contingent\Domain\Models\EnrollmentOrder;
use Illuminate\Database\Eloquent\Factories\Factory;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<EnrollmentOrder> */
final class EnrollmentOrderFactory extends Factory
{
    protected $model = EnrollmentOrder::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'order_no' => fake()->numerify('###'), 'issued_on' => '2026-09-01', 'order_type' => 'admission', 'signed_by' => fake()->uuid(), 'is_external' => false];
    }
}
