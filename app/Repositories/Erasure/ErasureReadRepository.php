<?php

declare(strict_types=1);

namespace App\Repositories\Erasure;

use App\Models\User\User;

/**
 * Read-side каскада Right-to-Erasure. Намеренно ищет ученика ВКЛЮЧАЯ уже мягко удалённых
 * (withTrashed) — каскад должен быть идемпотентным: повторный прогон по стёртому ученику
 * не падает, а просто не находит «живых» данных для удаления.
 */
final readonly class ErasureReadRepository
{
    /**
     * Ученик по id или null, если такого пользователя нет вовсе. Soft-deleted возвращаются —
     * на них каскад выполняется как безопасный no-op.
     */
    public function findStudent(string $studentId): ?User
    {
        return User::withTrashed()->whereKey($studentId)->first();
    }
}
