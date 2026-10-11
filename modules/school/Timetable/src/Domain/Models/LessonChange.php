<?php

declare(strict_types=1);

namespace Timetable\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Timetable\Database\Factories\LessonChangeFactory;
use Timetable\Domain\Enums\LessonChangeType;

/**
 * @property string $id
 * @property string $school_id
 * @property CarbonImmutable $date
 * @property string|null $timetable_entry_id
 * @property LessonChangeType $change_type
 * @property CarbonImmutable|null $moved_to_date
 * @property string|null $substitute_teacher_id
 * @property string|null $room_id
 * @property string|null $period_id
 * @property string|null $class_subject_id
 * @property string|null $comment
 * @property string $created_by
 */
#[PersonalData(subject: 'created_by')]
#[Table(name: 'sch_lesson_changes')]
final class LessonChange extends Model
{
    /** @use HasFactory<LessonChangeFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'date' => 'immutable_date',
            'moved_to_date' => 'immutable_date',
            'change_type' => LessonChangeType::class,
        ];
    }

    protected static function newFactory(): LessonChangeFactory
    {
        return LessonChangeFactory::new();
    }
}
