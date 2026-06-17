<?php

declare(strict_types=1);

namespace Database\Factories\Library;

use App\Models\Library\DigitalTextbook;
use App\Models\Library\TextbookPage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TextbookPage>
 */
class TextbookPageFactory extends Factory
{
    protected $model = TextbookPage::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'digital_textbook_id' => DigitalTextbook::factory(),
            'page_number' => fake()->numberBetween(1, 300),
            'content_text' => fake()->paragraph(),
            'content_json' => null,
            'tasks' => [
                ['number' => 1, 'text' => fake()->sentence(), 'type' => 'exercise'],
            ],
            'topics' => fake()->words(3),
            'section_title' => fake()->sentence(3),
            'has_formulas' => fake()->boolean(),
            'has_figures' => fake()->boolean(),
            'confidence_score' => fake()->randomFloat(2, 0.7, 1),
        ];
    }
}
