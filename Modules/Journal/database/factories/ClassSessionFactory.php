<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Journal\Domain\Models\ClassSession;
use LogicException;
use SchoolOrg\Domain\Models\ClassSubject;

/** @extends Factory<ClassSession> */
final class ClassSessionFactory extends Factory
{
    protected $model = ClassSession::class;

    public function definition(): array
    {
        return [
            'class_subject_id' => ClassSubject::factory(),
            'school_id' => fn (array $attributes) => self::classSubject($attributes)->school_id,
            'class_id' => fn (array $attributes) => self::classSubject($attributes)->class_id,
            'group_id' => fn (array $attributes) => self::classSubject($attributes)->group_id,
            'date' => '2026-09-14', 'period_id' => null, 'timetable_entry_id' => null,
            'planned_teacher_id' => null, 'room_id' => null,
            'status' => 'planned', 'delivery_mode' => 'onsite',
            'conducted_by' => null, 'topic' => null, 'notes' => null,
        ];
    }

    /** @param  array<mixed>  $attributes */
    private static function classSubject(array $attributes): ClassSubject
    {
        $subject = $attributes['class_subject_id'];

        if ($subject instanceof ClassSubject) {
            return $subject;
        }

        $key = $subject instanceof Model ? $subject->getKey() : $subject;

        if (! is_int($key) && ! is_string($key)) {
            throw new LogicException('The class subject factory key must be an integer or string.');
        }

        return ClassSubject::query()->whereKey($key)->firstOrFail();
    }
}
