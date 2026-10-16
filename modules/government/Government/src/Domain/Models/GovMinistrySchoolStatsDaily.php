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
 * @property string|null $generation_id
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
            'source_provenance' => 'array',
        ];
    }

    protected static function newFactory(): GovMinistrySchoolStatsDailyFactory
    {
        return GovMinistrySchoolStatsDailyFactory::new();
    }

    /**
     * C2.2: complete generation ids among this school's rows. Two single-table reads keep every school query
     * tenant-predicated (the SQL guard rejects a mixed school/platform subquery); bounded by the school's own rows.
     *
     * @return list<string>
     */
    public static function completeGenerationIds(string $ministryId, string $schoolId): array
    {
        $stats = new self;
        $ids = self::query()
            ->where($stats->qualifyColumn('ministry_id'), $ministryId)
            ->where($stats->qualifyColumn('school_id'), $schoolId)
            ->whereNotNull($stats->qualifyColumn('generation_id'))
            ->distinct()
            ->pluck($stats->qualifyColumn('generation_id'))
            ->all();
        if ($ids === []) {
            return [];
        }

        return GovProjectionGeneration::query()->whereIn('id', $ids)->where('status', 'complete')->pluck('id')->map(fn ($id): string => (string) $id)->all();
    }

    /**
     * C2.2: newest visible row of a school: rows of complete generations or legacy rows without one. The SQL guard
     * forbids OR on school tables, so both candidates are read separately and the newer one wins.
     */
    public static function latestVisible(string $ministryId, string $schoolId): ?self
    {
        $stats = new self;
        $base = fn () => self::query()
            ->where($stats->qualifyColumn('ministry_id'), $ministryId)
            ->where($stats->qualifyColumn('school_id'), $schoolId)
            ->orderByDesc($stats->qualifyColumn('date'))
            ->orderByDesc($stats->qualifyColumn('updated_at'));
        $ids = self::completeGenerationIds($ministryId, $schoolId);
        $candidates = array_filter([
            $base()->whereNull($stats->qualifyColumn('generation_id'))->first(),
            $ids === [] ? null : $base()->whereIn($stats->qualifyColumn('generation_id'), $ids)->reorder()
                ->orderByDesc($stats->qualifyColumn('date'))->orderByDesc($stats->qualifyColumn('generation_id'))->first(),
        ]);
        // Newer date wins; on the same date a generation row (newest uuid7 generation) beats a legacy row.
        usort($candidates, fn (self $a, self $b): int => [$b->date?->format('Y-m-d'), $b->generation_id !== null] <=> [$a->date?->format('Y-m-d'), $a->generation_id !== null]);

        return $candidates[0] ?? null;
    }
}
