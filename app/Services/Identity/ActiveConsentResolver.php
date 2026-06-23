<?php

declare(strict_types=1);

namespace App\Services\Identity;

use App\Enums\Identity\ConsentType;
use App\Models\Identity\Consent;

/**
 * Резолвер активного согласия на обработку ПД.
 *
 * idt_consents — append-only: отзыв согласия не правит строку, а добавляет новую с granted=false.
 * Поэтому «активно ли согласие» = взять последнюю по granted_at строку нужного типа для ученика
 * и посмотреть её granted. Сравнивать с created_at нельзя — у модели timestamps выключены,
 * единственная временная ось здесь granted_at.
 */
final readonly class ActiveConsentResolver
{
    public function hasActive(string $studentId, ConsentType $type): bool
    {
        $latest = Consent::query()
            ->where('student_id', $studentId)
            ->where('type', $type)
            ->orderByDesc('granted_at')
            ->first();

        return $latest?->granted === true;
    }
}
