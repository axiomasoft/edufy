<?php

declare(strict_types=1);

namespace Timetable\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use SchoolOrg\Domain\Models\ClassSubject;
use Timetable\Database\Factories\TimetableEntryFactory;
use Timetable\Domain\Enums\WeekParity;

/**
 * @property string $id
 * @property string $school_id
 * @property string|null $class_id
 * @property string|null $group_id
 * @property string $class_subject_id
 * @property string $period_id
 * @property int $weekday
 * @property WeekParity $week_parity
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_to
 * @property string|null $room_id
 * @property string|null $teacher_id
 * @property string|null $substitution_for_teacher_id
 * @property string|null $substitution_reason
 */
#[PersonalData(subject: 'teacher_id')]
#[Table(name: 'sch_timetable_entries')]
final class TimetableEntry extends Model
{
    /** @use HasFactory<TimetableEntryFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_date',
            'valid_to' => 'immutable_date',
            'week_parity' => WeekParity::class,
        ];
    }

    /** @return BelongsTo<Period, $this> */
    public function period(): BelongsTo
    {
        return $this->belongsTo(related: Period::class);
    }

    protected static function booted(): void
    {
        self::saving(function (self $entry): void {
            if (($entry->class_id === null) === ($entry->group_id === null)) {
                throw new LogicException('Запись сетки адресуется ровно классу или группе.');
            }

            $subject = ClassSubject::query()
                ->whereKey($entry->class_subject_id)
                ->where(column: 'school_id', operator: '=', value: $entry->school_id)
                ->first();

            if ($subject === null || $subject->class_id !== $entry->class_id || $subject->group_id !== $entry->group_id) {
                throw new LogicException('Аудитория записи сетки должна совпадать с преподаванием.');
            }

            $periodInSchool = Period::query()
                ->whereKey($entry->period_id)
                ->where(column: 'school_id', operator: '=', value: $entry->school_id)
                ->exists();

            if (! $periodInSchool) {
                throw new LogicException('Слот записи сетки должен принадлежать её школе.');
            }
        });
    }

    protected static function newFactory(): TimetableEntryFactory
    {
        return TimetableEntryFactory::new();
    }
}
