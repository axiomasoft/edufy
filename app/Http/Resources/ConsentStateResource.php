<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Identity\Consent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Текущее состояние согласия по одному типу — это ПОСЛЕДНЯЯ по granted_at строка
 * (student_id, type). GET отдаёт по одному такому состоянию на каждый существующий тип,
 * а не всю историю: клиенту важно «активно ли сейчас», а не журнал изменений.
 *
 * @mixin Consent
 */
final class ConsentStateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => $this->type->value,
            'granted' => $this->granted,
            'policy_version' => $this->policy_version,
            'granted_at' => $this->granted_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
        ];
    }
}
