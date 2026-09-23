<?php

declare(strict_types=1);

namespace Moderation\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Moderation\Database\Factories\ReportFactory;
use Moderation\Domain\Enums\ReportReason;
use Moderation\Domain\Enums\ReportResolution;
use Moderation\Domain\Enums\ReportStatus;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;
use Platform\Infrastructure\StateMachine\HasStateMachine;

/**
 * @property string $id
 * @property string|null $school_id
 * @property string|null $reporter_id
 * @property string $reportable_type
 * @property string|null $reportable_id
 * @property string|null $reportable_ref
 * @property ReportReason $reason
 * @property string|null $comment
 * @property string|null $ai_task_id
 * @property ReportStatus $status
 * @property string|null $resolved_by
 * @property ReportResolution|null $resolution
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'reporter_id')]
#[Table(name: 'mod_reports')]
final class Report extends Model
{
    /** @use HasFactory<ReportFactory> */
    use BelongsToSchool, HasFactory, HasStateMachine, HasUuids;

    protected $guarded = [];

    public function allowsPlatformSchoolRows(): bool
    {
        return true;
    }

    protected function casts(): array
    {
        return [
            'reason' => ReportReason::class,
            'status' => ReportStatus::class,
            'resolution' => ReportResolution::class,
            'resolved_at' => 'immutable_datetime',
        ];
    }

    protected static function newFactory(): ReportFactory
    {
        return ReportFactory::new();
    }
}
