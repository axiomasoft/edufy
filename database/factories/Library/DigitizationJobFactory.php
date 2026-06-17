<?php

declare(strict_types=1);

namespace Database\Factories\Library;

use App\Enums\Library\DigitizationJobStatus;
use App\Enums\Library\DigitizationJobType;
use App\Models\Library\DigitalTextbook;
use App\Models\Library\DigitizationJob;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DigitizationJob>
 */
class DigitizationJobFactory extends Factory
{
    protected $model = DigitizationJob::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'digital_textbook_id' => DigitalTextbook::factory(),
            'job_type' => fake()->randomElement(DigitizationJobType::cases()),
            'status' => DigitizationJobStatus::Queued,
            'queue_name' => 'digitization',
            'attempts' => 0,
            'error_message' => null,
            'started_at' => null,
            'finished_at' => null,
        ];
    }
}
