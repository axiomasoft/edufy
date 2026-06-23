<?php

declare(strict_types=1);

namespace App\Models\Identity;

use App\Models\Education\Discipline;
use App\Models\User\User;
use Database\Factories\Identity\KnowledgeMapFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Карта знаний ученика: уровень владения (mastery 0–1) по теме/подтеме дисциплины, паттерны
 * ошибок. discipline_id (v2) заменил строковый subject. Уникальна по (student, discipline, topic, subtopic).
 */
#[Table(name: 'idt_knowledge_map')]
#[Fillable([
    'student_id', 'discipline_id', 'topic', 'subtopic', 'mastery',
    'sessions_count', 'error_count', 'error_patterns', 'last_practiced_at',
])]
final class KnowledgeMap extends Model
{
    /** @use HasFactory<KnowledgeMapFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'mastery' => 'float',
            'sessions_count' => 'integer',
            'error_count' => 'integer',
            'error_patterns' => 'array',
            'last_practiced_at' => 'datetime',
        ];
    }

    /**
     * Карта знаний конкретного ученика — повторяемый предикат чтения.
     *
     * @param  Builder<KnowledgeMap>  $query
     * @return Builder<KnowledgeMap>
     */
    public function scopeForStudent(Builder $query, string $studentId): Builder
    {
        return $query->where('student_id', $studentId);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    /**
     * @return BelongsTo<Discipline, $this>
     */
    public function discipline(): BelongsTo
    {
        return $this->belongsTo(Discipline::class);
    }
}
