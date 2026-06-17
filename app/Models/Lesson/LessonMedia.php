<?php

declare(strict_types=1);

namespace App\Models\Lesson;

use App\Enums\Lesson\LessonMediaType;
use Database\Factories\Lesson\LessonMediaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Запись урока (видео экрана/доски или аудио) в объектном хранилище. Видео лица на сервер
 * не пишется (edge-AI). Retention ≤ 30 дней (expires_at), затем архив/удаление.
 */
#[Table(name: 'lsn_media')]
#[Fillable([
    'lesson_id', 'media_type', 'storage_url', 'storage_key', 'duration_sec',
    'file_size_bytes', 'is_archived', 'archived_at', 'expires_at',
])]
final class LessonMedia extends Model
{
    /** @use HasFactory<LessonMediaFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'media_type' => LessonMediaType::class,
            'duration_sec' => 'integer',
            'file_size_bytes' => 'integer',
            'is_archived' => 'boolean',
            'archived_at' => 'datetime',
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Lesson, $this> */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }
}
