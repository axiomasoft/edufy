<?php

declare(strict_types=1);

namespace App\Actions\Student;

use App\Dto\Actions\Student\CreateStudentCommand;
use App\Models\Identity\StudentProfile;
use App\Repositories\Student\StudentStoreRepository;
use Illuminate\Support\Facades\DB;

/**
 * Заведение профиля ученика родителем (US-001). Одной транзакцией создаём User-ученика,
 * его 1:1-профиль (idt_student_profiles) и связь родитель↔ученик (idt_parent_links):
 * либо появляется всё, либо ничего — осиротевший User без профиля/связи недопустим.
 *
 * is_primary новой связи = true, если у родителя ещё нет первичной связи на этого ребёнка,
 * иначе false (правило среза US-001).
 */
final readonly class CreateStudentAction
{
    public function __construct(
        private StudentStoreRepository $students,
    ) {}

    public function execute(CreateStudentCommand $command): StudentProfile
    {
        return DB::transaction(function () use ($command): StudentProfile {
            $parentId = (string) $command->parent->getKey();

            $student = $this->students->createStudentUser(
                name: $command->name,
                email: $command->email,
            );

            $studentId = (string) $student->getKey();

            $profile = $this->students->createProfile(
                studentId: $studentId,
                grade: $command->grade,
                schoolId: $command->schoolId,
                regionId: $command->regionId,
            );

            $isPrimary = ! $this->students->hasPrimaryLink(
                parentId: $parentId,
                studentId: $studentId,
            );

            $this->students->createParentLink(
                parentId: $parentId,
                studentId: $studentId,
                relation: $command->relation,
                isPrimary: $isPrimary,
            );

            return $profile->setRelation('student', $student);
        });
    }
}
