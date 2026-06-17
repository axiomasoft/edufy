<?php

declare(strict_types=1);

namespace Database\Factories\Lesson;

use App\Enums\Lesson\LessonMediaType;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonMedia;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LessonMedia>
 */
class LessonMediaFactory extends Factory
{
    protected $model = LessonMedia::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lesson_id' => Lesson::factory(),
            'media_type' => LessonMediaType::Video,
            'storage_url' => fake()->url(),
            'storage_key' => 'lessons/'.fake()->uuid().'.mp4',
            'duration_sec' => fake()->numberBetween(600, 3600),
            'file_size_bytes' => fake()->numberBetween(1_000_000, 500_000_000),
            'is_archived' => false,
            'archived_at' => null,
            'expires_at' => now()->addDays(30),
        ];
    }
}
