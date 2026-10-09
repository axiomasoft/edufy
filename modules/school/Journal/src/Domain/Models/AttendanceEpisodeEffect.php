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
use Journal\Database\Factories\AttendanceEpisodeEffectFactory;

/**
 * @property string $id
 * @property string $school_id
 * @property string $episode_id
 * @property string $class_session_id
 * @property string $student_id
 * @property array<string, mixed>|null $previous
 * @property bool $overridden
 * @property string $applied_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[PersonalData(subject: 'student_id')]
#[Table(name: 'jrn_attendance_episode_effects')]
final class AttendanceEpisodeEffect extends Model
{
    /** @use HasFactory<AttendanceEpisodeEffectFactory> */
    use BelongsToSchool, HasFactory, HasUuids;

    protected $guarded = [];

    protected static function newFactory(): AttendanceEpisodeEffectFactory
    {
        return AttendanceEpisodeEffectFactory::new();
    }

    protected function casts(): array
    {
        return ['previous' => 'array', 'overridden' => 'boolean'];
    }
}
