<?php

declare(strict_types=1);

namespace Database\Factories\Library;

use App\Enums\Library\DigitizationRequestStatus;
use App\Models\Education\Discipline;
use App\Models\Library\DigitizationRequest;
use App\Models\User\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DigitizationRequest>
 */
class DigitizationRequestFactory extends Factory
{
    protected $model = DigitizationRequest::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'requested_by' => User::factory(),
            'discipline_id' => Discipline::factory(),
            'title' => fake()->sentence(3),
            'author' => fake()->name(),
            'publisher' => fake()->company(),
            'edition_year' => fake()->numberBetween(2015, 2026),
            'region_id' => null,
            'uploaded_file_url' => null,
            'status' => DigitizationRequestStatus::Pending,
            'review_comment' => null,
            'processed_material_id' => null,
        ];
    }
}
