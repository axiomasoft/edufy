<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Session\StartSessionAction;
use App\Dto\Actions\Session\StartSessionCommand;
use App\Guards\AppGuard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Session\StartSessionRequest;
use App\Http\Resources\SessionResource;
use App\Models\User\User;
use App\Permissions\LessonPermission;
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
}
