<?php

declare(strict_types=1);

namespace App\Models\Lesson;

use App\Enums\Lesson\TaskSource;
use App\Enums\Lesson\TaskStatus;
use App\Models\AI\Session;
use Database\Factories\Lesson\SessionTaskFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Задача внутри ИИ-сессии. ИИ обязан подтвердить понятое условие до начала решения
 * (защита от ошибки VLM-распознавания). Считает попытки и использованные подсказки.
 */
#[Table(name: 'lsn_tasks')]
#[Fillable([
    'ai_session_id', 'assignment_id', 'task_text', 'task_source', 'status',
    'attempts', 'hints_used', 'started_at', 'completed_at',
])]
final class SessionTask extends Model
{
    /** @use HasFactory<SessionTaskFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'task_source' => TaskSource::class,
            'status' => TaskStatus::class,
            'attempts' => 'integer',
            'hints_used' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Session, $this> */
    public function aiSession(): BelongsTo
    {
        return $this->belongsTo(Session::class, 'ai_session_id');
    }

    /** @return BelongsTo<Assignment, $this> */
    public function assignment(): BelongsTo
    {
        return $this->belongsTo(Assignment::class);
    }
}
