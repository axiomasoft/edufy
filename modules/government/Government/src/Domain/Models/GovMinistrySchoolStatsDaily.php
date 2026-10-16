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
     * Pin the accepted head once. Each link replaces its whole declared window (including absent rows), preserving
     * only outside-scope history from its explicit accepted parent. Never union unrelated complete generations.
     *
     * @return list<self>
     */
    public static function visibleRows(string $ministryId, string $schoolId): array
    {
        $head = GovProjectionPublication::query()->whereKey('daily_stats')->sole()->generation_id;
        $covered = [];
        $seen = [];
        $rows = [];
        $stats = new self;
        while ($head !== null) {
            if (isset($seen[$head])) {
                throw new \LogicException('Daily publication lineage contains a cycle.');
            }
            $seen[$head] = true;
            $generation = GovProjectionGeneration::query()->findOrFail($head);
            if ($generation->status !== 'complete' || $generation->published_at === null
                || ! in_array($generation->publication_mode, ['replace_window', 'replace_school_window'], true)) {
                throw new \LogicException('Daily publication lineage is not verified.');
            }
            if ($generation->scope_school_id === null || $generation->scope_school_id === $schoolId) {
                $from = $generation->window_from->toDateString();
                $to = $generation->window_to->toDateString();
                $candidates = self::query()->where($stats->qualifyColumn('school_id'), $schoolId)
                    ->where($stats->qualifyColumn('ministry_id'), $ministryId)
                    ->where($stats->qualifyColumn('generation_id'), $head)
                    ->whereBetween($stats->qualifyColumn('date'), [$from, $to])->get();
                foreach ($candidates as $row) {
                    $date = $row->date->toDateString();
                    $replaced = false;
                    foreach ($covered as [$start, $end]) {
                        if ($date >= $start && $date <= $end) {
                            $replaced = true;
                            break;
                        }
                    }
                    if (! $replaced && ($row->source_provenance['completeness'] ?? null) === 'complete') {
                        $rows[] = $row;
                    }
                }
                // Absence is authoritative within scope, even for schools absent from the new directory snapshot.
                $covered[] = [$from, $to];
            }
            $head = $generation->base_generation_id;
        }
        usort($rows, fn (self $a, self $b): int => $b->date <=> $a->date);

        return $rows;
    }

    /** @return list<string> IDs contributing rows to the accepted snapshot, never arbitrary complete generations. */
    public static function completeGenerationIds(string $ministryId, string $schoolId): array
    {
        return array_values(array_unique(array_map(fn (self $row): string => (string) $row->generation_id,
            self::visibleRows($ministryId, $schoolId))));
    }

    public static function latestVisible(string $ministryId, string $schoolId): ?self
    {
        return self::visibleRows($ministryId, $schoolId)[0] ?? null;
    }
}
