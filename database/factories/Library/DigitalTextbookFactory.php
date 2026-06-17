<?php

declare(strict_types=1);

namespace Database\Factories\Library;

use App\Enums\Library\ProcessingStatus;
use App\Models\Education\Material;
use App\Models\Library\DigitalTextbook;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DigitalTextbook>
 */
class DigitalTextbookFactory extends Factory
{
    protected $model = DigitalTextbook::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $totalPages = fake()->numberBetween(50, 300);

        return [
            'material_id' => Material::factory(),
            'processing_status' => ProcessingStatus::Ready,
            'total_pages' => $totalPages,
            'processed_pages' => $totalPages,
            'processing_model' => 'gpt-4-vision',
            'processing_started_at' => now()->subHours(2),
            'processing_completed_at' => now()->subHour(),
            'source_file_url' => fake()->url(),
            'vectorization_status' => ProcessingStatus::Ready,
            'last_embedded_at' => now()->subHour(),
        ];
    }
}
