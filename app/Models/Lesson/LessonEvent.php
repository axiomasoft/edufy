<?php

declare(strict_types=1);

namespace App\Models\Lesson;

use App\Enums\Lesson\LessonEventTrigger;
use App\Enums\Lesson\LessonEventType;
use App\Enums\Lesson\StudentPose;
use Database\Factories\Lesson\LessonEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Высокочастотное append-only событие телеметрии урока (внимание, поза, подсказки, ответы).
 * Время события — собственный столбец `ts`, поэтому Laravel-таймстемпы выключены. FK-light:
 * lesson_id/ai_session_id/student_id хранятся как uuid без констрейнтов (см. миграцию).
 */
#[Table(name: 'lsn_events')]
#[Fillable([
    'lesson_id', 'ai_session_id', 'student_id', 'ts', 'event_type', 'trigger_type',
    'attention_score', 'gaze_on_screen', 'is_writing', 'writing_pause_sec', 'pose', 'payload',
])]
final class LessonEvent extends Model
{
    /** @use HasFactory<LessonEventFactory> */
    use HasFactory;

    use HasUuids;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ts' => 'datetime',
            'event_type' => LessonEventType::class,
            'trigger_type' => LessonEventTrigger::class,
            'attention_score' => 'float',
            'gaze_on_screen' => 'boolean',
            'is_writing' => 'boolean',
            'writing_pause_sec' => 'integer',
            'pose' => StudentPose::class,
            'payload' => 'array',
        ];
    }
}
