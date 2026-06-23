<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AI\Session;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Ответ на старт ИИ-сессии. ws_url — статичная константа из конфига (реальный WS-канал
 * открывает отдельный срез), edge_ai_required всегда false в MVP.
 *
 * @mixin Session
 */
final class SessionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ws_url' => (string) config('edufy.session.ws_url'),
            'edge_ai_required' => (bool) config('edufy.session.edge_ai_required', false),
        ];
    }
}
