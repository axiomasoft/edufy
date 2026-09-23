<?php

declare(strict_types=1);

namespace Timetable\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Domain\Models\BelongsToSchool;
use Timetable\Database\Factories\BellScheduleFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $name
 * @property bool $is_default
 * @property bool $is_active
 */
#[Table(name: 'sch_bell_schedules')]
final class BellSchedule extends Model
{
    /** @use HasFactory<BellScheduleFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'is_active' => 'boolean'];
    }

    protected static function newFactory(): BellScheduleFactory
    {
        return BellScheduleFactory::new();
    }
}
