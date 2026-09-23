<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\CalendarDayFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $academic_year_id
 * @property Carbon $date
 * @property string $day_type
 * @property int|null $grade
 * @property string|null $class_id
 * @property int|null $moved_from_weekday
 * @property string|null $comment
 */
#[Table(name: 'org_calendar_days')]
final class CalendarDay extends Model
{
    /** @use HasFactory<CalendarDayFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    protected static function newFactory(): CalendarDayFactory
    {
        return CalendarDayFactory::new();
    }
}
