<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\AttendanceFactory;
use Journal\Domain\Enums\AttendanceStatus;
use Journal\Domain\Enums\ExcuseType;
use Edufy\Kernel\Lifecycle\PersonalData;
use Edufy\Kernel\Tenancy\BelongsToSchool;

/**
 * @property string $id
 * @property string $school_id
 * @property string $class_session_id
 * @property string $student_id
 * @property CarbonImmutable $date
 * @property AttendanceStatus $status
 * @property int|null $minutes_late
 * @property ExcuseType|null $excuse_type
 * @property string|null $comment
 * @property string|null $marked_by
 * @property string|null $absence_episode_id
 * @property string $source
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_attendance')]
final class Attendance extends Model
{
    /** @use HasFactory<AttendanceFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['date' => 'immutable_date', 'excuse_type' => ExcuseType::class, 'status' => AttendanceStatus::class];
    }

    protected static function newFactory(): AttendanceFactory
    {
        return AttendanceFactory::new();
    }
}
