<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Journal\Domain\Models\AbsenceEpisode;
use Journal\Domain\Models\AttendanceEpisodeEffect;
use Journal\Domain\Models\ClassSession;
use LogicException;

/** @extends Factory<AttendanceEpisodeEffect> */
final class AttendanceEpisodeEffectFactory extends Factory
{
    protected $model = AttendanceEpisodeEffect::class;

    public function definition(): array
    {
        return [
            'episode_id' => AbsenceEpisode::factory(),
            'school_id' => fn (array $attributes) => self::episode($attributes)->school_id,
            'student_id' => fn (array $attributes) => self::episode($attributes)->student_id,
            'class_session_id' => ClassSession::factory(),
            'previous' => null,
            'overridden' => false,
            'applied_by' => (string) Str::uuid7(),
        ];
    }

    /** @param  array<mixed>  $attributes */
    private static function episode(array $attributes): AbsenceEpisode
    {
        $episode = $attributes['episode_id'];

        if ($episode instanceof AbsenceEpisode) {
            return $episode;
        }

        $key = $episode instanceof Model ? $episode->getKey() : $episode;

        if (! is_int($key) && ! is_string($key)) {
            throw new LogicException('The absence episode factory key must be an integer or string.');
        }

        return AbsenceEpisode::query()->whereKey($key)->firstOrFail();
    }
}
