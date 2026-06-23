<?php

declare(strict_types=1);

namespace App\Support\Authorization;

use App\Models\Identity\ParentLink;
use App\Models\User\User;

/**
 * Проверяет, что аутентифицированный родитель действительно опекает ученика — то есть
 * существует строка idt_parent_links(parent_id, student_id). Это единственный барьер
 * против IDOR: без связи нельзя ни читать, ни менять согласия чужого ребёнка.
 *
 * Намеренно НЕ смотрит на consent_given/is_primary — связь либо есть, либо нет; статус
 * согласия здесь ни при чём (иначе родитель не смог бы заново дать отозванное согласие).
 */
final readonly class GuardianGuard
{
    /**
     * Бросает 403 NOT_GUARDIAN, если у родителя нет связи с этим учеником.
     */
    public function ensureGuardianOf(User $parent, string $studentId): void
    {
        $isGuardian = ParentLink::query()
            ->where('parent_id', $parent->getKey())
            ->where('student_id', $studentId)
            ->exists();

        if (! $isGuardian) {
            throw new ApiError(
                statusCode: 403,
                errorCode: 'NOT_GUARDIAN',
                message: 'Вы не являетесь законным представителем этого ученика.',
            );
        }
    }
}
