<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\AttendanceEpisodeEffect;
use Journal\Domain\Models\ClassSession;

/** @extends Factory<AttendanceEpisodeEffect> */
final class AttendanceEpisodeEffectFactory extends Factory
{
    protected $model = AttendanceEpisodeEffect::class;

    public function definition(): array
    {
        return ['episode_id' => AbsenceEpisode::factory(), 'school_id' => fn (array $attributes) => AbsenceEpisode::query()->findOrFail($attributes['episode_id'])->school_id, 'student_id' => fn (array $attributes) => AbsenceEpisode::query()->findOrFail($attributes['episode_id'])->student_id, 'class_session_id' => ClassSession::factory(), 'previous' => null, 'overridden' => false, 'applied_by' => User::factory()];
    }
}
