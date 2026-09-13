<?php

declare(strict_types=1);

namespace Journal\Database\Factories;

use Identity\Domain\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Journal\Domain\Models\Attendance;
use Journal\Domain\Models\ClassSession;
use SchoolOrg\Domain\Models\School;

/** @extends Factory<Attendance> */
final class AttendanceFactory extends Factory
{
    protected $model = Attendance::class;

    public function definition(): array
    {
        return ['school_id' => School::factory(), 'class_session_id' => ClassSession::factory(), 'student_id' => User::factory(), 'date' => '2026-09-14', 'status' => 'present', 'minutes_late' => null, 'excuse_type' => null, 'comment' => null, 'marked_by' => User::factory()];
    }
}
