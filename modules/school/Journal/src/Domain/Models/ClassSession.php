<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\ClassSessionFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string|null $class_id
 * @property string|null $group_id
 * @property string $class_subject_id
 * @property string|null $timetable_entry_id
 * @property CarbonImmutable $date
 * @property string|null $period_id
 * @property string|null $topic
 * @property string|null $conducted_by
 * @property string|null $planned_teacher_id
 * @property string|null $room_id
 * @property string $status
 * @property string $delivery_mode
 * @property string|null $notes
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'conducted_by')]
#[Table(name: 'jrn_class_sessions')]
final class ClassSession extends Model
{
    /** @use HasFactory<ClassSessionFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'immutable_date'];
    }

    protected static function newFactory(): ClassSessionFactory
    {
        return ClassSessionFactory::new();
    }
}
