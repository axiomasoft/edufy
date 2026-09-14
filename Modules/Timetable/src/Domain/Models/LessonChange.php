<?php

declare(strict_types=1);

namespace Timetable\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;
use Timetable\Database\Factories\LessonChangeFactory;
use Timetable\Domain\Enums\LessonChangeType;

#[PersonalData(subject: 'created_by')]
#[Table(name: 'sch_lesson_changes')]
final class LessonChange extends Model
{
    /** @use HasFactory<LessonChangeFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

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
