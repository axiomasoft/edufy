<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\SubmissionFactory;
use Journal\Domain\Enums\SubmissionStatus;
use Platform\Domain\Models\BelongsToSchool;

#[\Platform\Contracts\PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_submissions')]
final class Submission extends Model
{
    /** @use HasFactory<SubmissionFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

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
