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
     * Найти сессию по id или null. Для owner-guard'а, где отсутствие сессии нужно отдать как
     * 403 (а не 404 через findOrFail) — чтобы не раскрывать существование чужих сессий.
     */
    public function find(string $sessionId): ?Session
    {
        return Session::query()->find($sessionId);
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
