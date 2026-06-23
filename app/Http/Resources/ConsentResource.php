<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Identity\Consent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ответ на создание строки согласия (201). Отдаём идентификатор и момент фиксации —
 * достаточно, чтобы клиент сослался на запись; сырой ПД здесь не выводим.
 *
 * @mixin Consent
 */
final class ConsentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->getKey(),
            'granted_at' => $this->granted_at?->toIso8601String(),
        ];
    }
}
