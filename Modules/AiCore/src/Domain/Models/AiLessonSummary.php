<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Database\Factories\AiLessonSummaryFactory;
use AiCore\Domain\Enums\SummaryVisibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string|null $school_id
 * @property string $student_id
 * @property string|null $lesson_id
 * @property string|null $class_session_id
 * @property string $audience
 * @property string $summary
 * @property array<string, mixed>|null $highlights
 * @property array<string, mixed>|null $concerns
 * @property string $ai_task_id
 * @property SummaryVisibility $visibility_status
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $viewed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'ai_lesson_summaries')]
final class AiLessonSummary extends Model
{
    /** @use HasFactory<AiLessonSummaryFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'highlights' => 'array',
            'concerns' => 'array',
            'visibility_status' => SummaryVisibility::class,
            'published_at' => 'immutable_datetime',
            'viewed_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): AiLessonSummaryFactory
    {
        return AiLessonSummaryFactory::new();
    }
}
