<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\SubmissionFactory;
use Journal\Domain\Enums\SubmissionStatus;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string $school_id
 * @property string $assignment_id
 * @property string $student_id
 * @property int $attempt
 * @property SubmissionStatus $status
 * @property CarbonImmutable|null $submitted_at
 * @property string|null $content_text
 * @property array<string, mixed>|null $answers
 * @property string|null $ai_task_id
 * @property array<string, mixed>|null $ai_feedback
 * @property string|null $ai_suggested_value
 * @property float|null $ai_confidence
 * @property string|null $teacher_feedback
 * @property string|null $reviewed_by
 * @property CarbonImmutable|null $reviewed_at
 * @property string|null $mark_id
 * @property string|null $term_id
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_submissions')]
final class Submission extends Model
{
    /** @use HasFactory<SubmissionFactory> */
    use BelongsToSchool, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['answers' => 'array', 'ai_feedback' => 'array', 'ai_confidence' => 'float', 'reviewed_at' => 'immutable_datetime', 'submitted_at' => 'immutable_datetime', 'status' => SubmissionStatus::class];
    }

    protected static function newFactory(): SubmissionFactory
    {
        return SubmissionFactory::new();
    }
}
