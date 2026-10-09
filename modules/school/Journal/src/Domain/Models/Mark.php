<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\MarkFactory;
use Journal\Domain\Enums\MarkKind;
use Journal\Domain\Enums\MarkSource;
use Journal\Domain\Queries\MarkQueryBuilder;
use LogicException;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $student_id
 * @property string $class_subject_id
 * @property string|null $class_session_id
 * @property string|null $assignment_id
 * @property string|null $submission_id
 * @property string|null $term_id
 * @property string|null $academic_year_id
 * @property MarkKind $mark_kind
 * @property string $value
 * @property string|null $numeric_value
 * @property string $scale_id
 * @property string|null $category_id
 * @property string $weight
 * @property string|null $comment
 * @property string $graded_by
 * @property MarkSource $source
 * @property string|null $ai_task_id
 * @property string|null $corrects_mark_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_marks')]
final class Mark extends Model
{
    /** @use HasFactory<MarkFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::creating(function (self $mark): void {
            if ($mark->source === MarkSource::AiConfirmed) {
                throw new LogicException('AI-подтверждённая оценка требует подтверждённый ai_task_id из контура AiCore.');
            }
        });
        self::updating(fn () => throw new LogicException('Оценка неизменяема: создайте коррекцию через MarkWriter.'));
        self::deleting(fn () => throw new LogicException('Оценки не удаляются.'));
    }

    public function update(array $attributes = [], array $options = [])
    {
        throw new LogicException('Оценка неизменяема: создайте коррекцию через MarkWriter.');
    }

    public function delete()
    {
        throw new LogicException('Оценки не удаляются.');
    }

    public function save(array $options = [])
    {
        if ($this->exists) {
            throw new LogicException('Оценка неизменяема: создайте коррекцию через MarkWriter.');
        }

        return parent::save($options);
    }

    public function newEloquentBuilder($query): MarkQueryBuilder
    {
        return new MarkQueryBuilder($query);
    }

    protected function casts(): array
    {
        return ['mark_kind' => MarkKind::class, 'numeric_value' => 'decimal:2', 'source' => MarkSource::class, 'weight' => 'decimal:2'];
    }

    protected static function newFactory(): MarkFactory
    {
        return MarkFactory::new();
    }
}
