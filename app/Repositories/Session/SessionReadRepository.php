<?php

declare(strict_types=1);

namespace App\Repositories\Session;

use App\Models\AI\Session;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Read-side ИИ-сессии. Видимость (владение учеником либо опекунство) решается в контроллере
 * owner-guard'ом / GuardianGuard'ом ДО обращения сюда — репозиторий лишь достаёт уже
 * разрешённые к показу записи. Несуществующая сессия → 404 через findOrFail
 * (ModelNotFoundException рендерится стандартным хендлером).
 */
final readonly class SessionReadRepository
{
    public function findOrFail(string $sessionId): Session
    {
        return Session::query()->findOrFail($sessionId);
    }

    /**
     * История сессий ученика, новые сверху. Постранично через стандартный
     * LengthAwarePaginator (?page&per_page разруливаются на уровне контроллера).
     *
     * @return LengthAwarePaginator<int, Session>
     */
    public function paginateForStudent(string $studentId, int $perPage): LengthAwarePaginator
    {
        return Session::query()
            ->forStudent($studentId)
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->paginate(perPage: $perPage);
    }
}
