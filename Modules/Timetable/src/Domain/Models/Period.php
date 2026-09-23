<?php

declare(strict_types=1);

namespace Timetable\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Platform\Domain\Models\BelongsToSchool;
use Timetable\Database\Factories\PeriodFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $bell_schedule_id
 * @property int $number
 * @property string|null $name
 * @property string $starts_at
 * @property string $ends_at
 */
#[Table(name: 'sch_periods')]
final class Period extends Model
{
    /** @use HasFactory<PeriodFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected static function booted(): void
    {
        self::saving(function (self $period): void {
            $belongsToSchool = BellSchedule::query()
                ->whereKey($period->bell_schedule_id)
                ->where(column: 'school_id', operator: '=', value: $period->school_id)
                ->exists();

            if (! $belongsToSchool) {
                throw new LogicException('Слот должен принадлежать сетке звонков той же школы.');
            }
        });
    }

    protected static function newFactory(): PeriodFactory
    {
        return PeriodFactory::new();
    }
}
