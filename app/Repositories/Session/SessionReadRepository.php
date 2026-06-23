<?php

declare(strict_types=1);

namespace App\Repositories\Session;

use App\Models\AI\Session;

/**
 * Read-side ИИ-сессии. Видимость (владение учеником) решается в контроллере owner-guard'ом
 * ДО мутации — репозиторий лишь достаёт запись по id. Несуществующая сессия → 404 через
 * findOrFail (ModelNotFoundException рендерится стандартным хендлером).
 */
final readonly class SessionReadRepository
{
    public function findOrFail(string $sessionId): Session
    {
        return Session::query()->findOrFail($sessionId);
    }
}
