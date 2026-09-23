<?php

declare(strict_types=1);

namespace AiCore\Domain\Models;

use AiCore\Database\Factories\TchReportFactory;
use AiCore\Domain\Enums\TchReportStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $author_id
 * @property string $kind
 * @property string|null $class_id
 * @property string|null $class_subject_id
 * @property CarbonImmutable|null $period_from
 * @property CarbonImmutable|null $period_to
 * @property string $source
 * @property string|null $raw_transcript
 * @property array<string, mixed>|null $content_json
 * @property string $content_text
 * @property TchReportStatus $status
 * @property string|null $ai_task_id
 * @property CarbonImmutable|null $finalized_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'tch_reports')]
final class TchReport extends Model
{
    /** @use HasFactory<TchReportFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'content_json' => 'array',
            'status' => TchReportStatus::class,
            'period_from' => 'immutable_date:Y-m-d',
            'period_to' => 'immutable_date:Y-m-d',
            'finalized_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): TchReportFactory
    {
        return TchReportFactory::new();
    }
}
