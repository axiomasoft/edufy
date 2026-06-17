<?php

declare(strict_types=1);

namespace Database\Factories\Identity;

use App\Models\Education\Discipline;
use App\Models\Identity\ClassSubject;
use App\Models\Organization\SchoolClass;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClassSubject>
 */
class ClassSubjectFactory extends Factory
{
    protected $model = ClassSubject::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'class_id' => SchoolClass::factory(),
            'discipline_id' => Discipline::factory(),
            'teacher_id' => null,
            'ai_enabled' => true,
        ];
    }
}
