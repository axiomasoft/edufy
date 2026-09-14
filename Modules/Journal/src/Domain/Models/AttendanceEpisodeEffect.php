<?php

declare(strict_types=1);

namespace Journal\Domain\Models;

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Journal\Database\Factories\AttendanceEpisodeEffectFactory;
use Platform\Contracts\PersonalData;
use Platform\Domain\Models\BelongsToSchool;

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
