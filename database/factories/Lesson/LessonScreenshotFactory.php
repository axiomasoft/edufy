<?php

declare(strict_types=1);

namespace Database\Factories\Lesson;

use App\Enums\Lesson\ScreenshotTrigger;
use App\Models\AI\Session;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonScreenshot;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LessonScreenshot>
 */
class LessonScreenshotFactory extends Factory
{
    protected $model = LessonScreenshot::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lesson_id' => Lesson::factory(),
            'ai_session_id' => Session::factory(),
            'taken_at' => now(),
            'trigger_type' => ScreenshotTrigger::WritingPause,
            'image_hash' => hash('sha256', fake()->text()),
            'vlm_result_id' => null,
            'page_number' => fake()->numberBetween(1, 300),
            'textbook_page_id' => null,
        ];
    }
}
