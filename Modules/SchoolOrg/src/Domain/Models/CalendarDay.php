<?php

declare(strict_types=1);

namespace SchoolOrg\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;
use SchoolOrg\Database\Factories\CalendarDayFactory;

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
