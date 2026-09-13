<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\ClassSession;
use SchoolOrg\Domain\Models\ClassSubject;

/** @extends Factory<ClassSession> */
final class ClassSessionFactory extends Factory
{
    protected $model = ClassSession::class;

    public function definition(): array
    {
        return [
            'class_subject_id' => ClassSubject::factory(),
            'school_id' => fn (array $attributes) => ClassSubject::query()->findOrFail($attributes['class_subject_id'])->school_id,
            'class_id' => fn (array $attributes) => ClassSubject::query()->findOrFail($attributes['class_subject_id'])->class_id,
            'group_id' => fn (array $attributes) => ClassSubject::query()->findOrFail($attributes['class_subject_id'])->group_id,
            'date' => '2026-09-14', 'period_id' => null, 'timetable_entry_id' => null,
            'planned_teacher_id' => null, 'room_id' => null,
            'status' => 'planned', 'delivery_mode' => 'onsite',
            'conducted_by' => null, 'topic' => null, 'notes' => null,
        ];
    }
}
