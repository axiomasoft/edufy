<?php

declare(strict_types=1);

namespace App\Repositories\Student;

use App\Models\Identity\StudentProfile;

/**
 * Read-side профиля ученика. Видимость (опекун-владелец либо сам ученик) решается
 * в контроллере через GuardianGuard/owner-guard ДО обращения сюда — репозиторий
 * лишь достаёт уже разрешённую к показу запись.
 */
final readonly class StudentReadRepository
{
    /**
     * Профиль ученика по id; null, если профиля нет.
     */
    public function findProfile(string $studentId): ?StudentProfile
    {
        return StudentProfile::query()
            ->with('student')
            ->whereKey($studentId)
            ->first();
    }
}
