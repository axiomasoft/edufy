<?php

declare(strict_types=1);

namespace Analytics\Domain\Models;

use Analytics\Database\Factories\SchoolAnalyticsDailyFactory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property CarbonImmutable $date
 * @property string|null $attendance_rate
 * @property string|null $avg_mark
 * @property int $at_risk_students_count
 * @property int $open_moderation_reports_count
 * @property string|null $ai_credits_burn_rate_pct
 * @property int $enrollment_requests_pending_count
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'jrn_school_analytics_daily')]
final class SchoolAnalyticsDaily extends Model
{
    /** @use HasFactory<SchoolAnalyticsDailyFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'attendance_rate' => 'decimal:4',
            'avg_mark' => 'decimal:2',
            'ai_credits_burn_rate_pct' => 'decimal:2',
        ];
    }

    protected static function newFactory(): SchoolAnalyticsDailyFactory
    {
        return SchoolAnalyticsDailyFactory::new();
    }
}
