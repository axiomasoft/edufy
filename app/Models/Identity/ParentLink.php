<?php

declare(strict_types=1);

namespace App\Models\Identity;

use App\Enums\Identity\ParentRelation;
use App\Models\User\User;
use Database\Factories\Identity\ParentLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Связь родитель ↔ ученик. consent_given — денормализованный кеш актуального согласия
 * (источник истины — idt_consents). Без consent_given = true ИИ-сессии не запускаются.
 * Уникальна по (parent, student).
 */
#[Table(name: 'idt_parent_links')]
#[Fillable(['parent_id', 'student_id', 'relation', 'consent_given', 'consent_at', 'consent_ip', 'is_primary'])]
final class ParentLink extends Model
{
    /** @use HasFactory<ParentLinkFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'relation' => ParentRelation::class,
            'consent_given' => 'boolean',
            'consent_at' => 'datetime',
            'is_primary' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(User::class, 'parent_id');
    }

    /**
     * Связи конкретного ученика — повторяемый предикат каскада стирания.
     *
     * @param  Builder<ParentLink>  $query
     * @return Builder<ParentLink>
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
}
