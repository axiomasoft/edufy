<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Database\Factories\AiLessonSummaryFactory;
use AiCore\Domain\Enums\SummaryVisibility;
use AiCore\Infrastructure\Lifecycle\GuardsPersonalArtifactWrites;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property bool $excluded_from_aggregate
 * @property CarbonImmutable|null $tombstoned_at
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
    use BelongsToTenant, HasFactory, HasUuids;

    use GuardsPersonalArtifactWrites;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'excluded_from_aggregate' => 'boolean',
            'tombstoned_at' => 'immutable_datetime',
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
