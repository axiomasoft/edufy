<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Session\EndSessionAction;
use App\Actions\Session\StartSessionAction;
use App\Dto\Actions\Session\StartSessionCommand;
use App\Guards\AppGuard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Session\StartSessionRequest;
use App\Http\Resources\SessionEndResource;
use App\Http\Resources\SessionResource;
use App\Models\User\User;
use App\Permissions\LessonPermission;
use App\Repositories\Session\SessionReadRepository;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class SessionController extends Controller
{
    public function store(StartSessionRequest $request, StartSessionAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        // Право старта урока даёт роль student (через AzGuard). Без неё — 403.
        if (! $user->can(AppGuard::permission(LessonPermission::Start))) {
            abort(Response::HTTP_FORBIDDEN);
        }

        // Owner-guard: стартовать сессию можно только себе. Чужой student_id — IDOR, 403.
        if ($user->getKey() !== $request->studentId()) {
            abort(Response::HTTP_FORBIDDEN);
        }

        $session = $action->execute(new StartSessionCommand(
            studentId: $request->studentId(),
            subject: (string) $request->validated('subject'),
        ));

        return SessionResource::make($session)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Завершение ИИ-сессии владельцем. Несуществующая сессия → 404 (findOrFail), чужая → 403.
     * FSM-переход, расчёт длительности и диспатч отчёта — в EndSessionAction.
     */
    public function end(
        string $session,
        SessionReadRepository $sessions,
        EndSessionAction $action,
    ): JsonResponse {
        $sessionModel = $sessions->findOrFail($session);

        // Owner-guard: завершить сессию может только её ученик-владелец, иначе IDOR → 403.
        if ($sessionModel->student_id !== auth()->id()) {
            abort(Response::HTTP_FORBIDDEN);
        }

        $ended = $action->execute($sessionModel);

        return SessionEndResource::make($ended)->response();
    }
}
