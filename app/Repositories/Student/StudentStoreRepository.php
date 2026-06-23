<?php

declare(strict_types=1);

namespace App\Repositories\Student;

use App\Enums\Identity\ParentRelation;
use App\Enums\User\UserRole;
use App\Models\Identity\ParentLink;
use App\Models\Identity\StudentProfile;
use App\Models\User\User;
use Illuminate\Support\Str;

/**
 * Write-side заведения ученика: создаёт User-ученика, его 1:1-профиль и связь родитель↔ученик.
 * Транзакцией не владеет — работает внутри транзакции Action (CreateStudentAction).
 */
final readonly class StudentStoreRepository
{
    /**
     * Создаёт пользователя-ученика. Пароль не задаётся родителем при заведении профиля —
     * ставим случайный (ученик задаёт его позже через сброс/первый вход).
     */
    public function createStudentUser(string $name, string $email): User
    {
        return User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => Str::password(),
            'role' => UserRole::User,
        ]);
    }

    /**
     * Создаёт образовательный профиль (PK = student_id, 1:1 с users).
     */
    public function createProfile(string $studentId, ?int $grade, ?string $schoolId, ?string $regionId): StudentProfile
    {
        return StudentProfile::query()->create([
            'student_id' => $studentId,
            'grade' => $grade,
            'school_id' => $schoolId,
            'region_id' => $regionId,
        ]);
    }

    /**
     * Создаёт связь родитель↔ученик. is_primary первичности отдаётся вызывающим Action
     * (первичная связь — первая для этого родителя на этого ребёнка).
     */
    public function createParentLink(
        string $parentId,
        string $studentId,
        ParentRelation $relation,
        bool $isPrimary,
    ): ParentLink {
        return ParentLink::query()->create([
            'parent_id' => $parentId,
            'student_id' => $studentId,
            'relation' => $relation,
            'is_primary' => $isPrimary,
        ]);
    }

    /**
     * Есть ли у родителя уже первичная связь на этого ученика — определяет is_primary новой связи.
     */
    public function hasPrimaryLink(string $parentId, string $studentId): bool
    {
        return ParentLink::query()
            ->where('parent_id', $parentId)
            ->where('student_id', $studentId)
            ->where('is_primary', true)
            ->exists();
    }
}
