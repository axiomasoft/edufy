<?php

declare(strict_types=1);

namespace Database\Factories\Lesson;

use App\Enums\Lesson\LessonEventTrigger;
use App\Enums\Lesson\LessonEventType;
use App\Enums\Lesson\StudentPose;
use App\Models\AI\Session;
use App\Models\Identity\StudentProfile;
use App\Models\Lesson\Lesson;
use App\Models\Lesson\LessonEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<LessonEvent>
 */
class LessonEventFactory extends Factory
{
    protected $model = LessonEvent::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'lesson_id' => Lesson::factory(),
            'ai_session_id' => Session::factory(),
            'student_id' => StudentProfile::factory(),
            'ts' => now(),
            'event_type' => LessonEventType::AttentionUpdate,
            'trigger_type' => LessonEventTrigger::Auto,
            'attention_score' => fake()->randomFloat(2, 0, 1),
            'gaze_on_screen' => fake()->boolean(),
            'is_writing' => fake()->boolean(),
            'writing_pause_sec' => fake()->numberBetween(0, 120),
            'pose' => StudentPose::Sitting,
            'payload' => null,
        ];
    }
}
