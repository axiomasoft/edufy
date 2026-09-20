<?php

declare(strict_types=1);

namespace Government\Domain\Models;

use Carbon\CarbonImmutable;
use Government\Database\Factories\GovMinistrySchoolStatsDailyFactory;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $ministry_id
 * @property string $school_id
 * @property CarbonImmutable $date
 * @property string|null $attendance_rate
 * @property string|null $avg_mark
 * @property int $students_active_count
 * @property int $classes_count
 * @property int $staff_active_count
 * @property array<string, mixed>|null $students_active_by_class
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table(name: 'gov_ministry_school_stats_daily')]
final class GovMinistrySchoolStatsDaily extends Model
{
    /** @use HasFactory<GovMinistrySchoolStatsDailyFactory> */
    use HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'date' => 'immutable_date:Y-m-d',
            'attendance_rate' => 'decimal:4',
            'avg_mark' => 'decimal:2',
            'students_active_by_class' => 'array',
        ];
    }

    protected static function newFactory(): GovMinistrySchoolStatsDailyFactory
    {
        return GovMinistrySchoolStatsDailyFactory::new();
    }
}
