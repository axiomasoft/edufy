<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\SessionTask\CreateSessionTaskAction;
use App\Actions\SessionTask\UpdateSessionTaskAction;
use App\Enums\Lesson\TaskSource;
use App\Enums\Lesson\TaskStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\SessionTask\StoreSessionTaskRequest;
use App\Http\Requests\SessionTask\UpdateSessionTaskRequest;
use App\Http\Resources\SessionTaskResource;
use App\Models\AI\Session;
use App\Models\Lesson\SessionTask;
use App\Repositories\Session\SessionReadRepository;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ручки задач внутри ИИ-сессии: ученик-владелец создаёт задачу из текста условия и
 * подтверждает/правит её статус. Владение сессией и принадлежность задачи сессии проверяем
 * явно, а не через implicit binding, чтобы развести коды 403 (чужая сессия) и 404 (задача
 * не из этой сессии).
 */
final class SessionTaskController extends Controller
{
    public function __construct(
        private readonly SessionReadRepository $sessions,
    ) {}

    public function store(
        StoreSessionTaskRequest $request,
        string $session,
        CreateSessionTaskAction $createTask,
    ): JsonResponse {
        $sessionModel = $this->ownedSessionOrFail($session);

        $task = $createTask->execute(
            session: $sessionModel,
            taskText: $request->string('task_text')->toString(),
            taskSource: TaskSource::from($request->string('task_source')->toString()),
        );

        return SessionTaskResource::make($task)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(
        UpdateSessionTaskRequest $request,
        string $session,
        string $task,
        UpdateSessionTaskAction $updateTask,
    ): JsonResponse {
        $sessionModel = $this->ownedSessionOrFail($session);
        $taskModel = $this->sessionTaskOrFail($sessionModel, $task);

        /** @var array{task_text?: string, attempts?: int, hints_used?: int, status?: TaskStatus} $attributes */
        $attributes = $request->safe()->except('status');

        if ($request->has('status')) {
            $attributes['status'] = TaskStatus::from($request->string('status')->toString());
        }

        $updated = $updateTask->execute(task: $taskModel, attributes: $attributes);

        return SessionTaskResource::make($updated)->response();
    }

    /**
     * Сессия должна существовать и принадлежать аутентифицированному ученику.
     * Несуществующую сессию тоже отдаём как 403, чтобы не раскрывать наличие чужих сессий.
     */
    private function ownedSessionOrFail(string $sessionId): Session
    {
        $session = $this->sessions->find($sessionId);

        abort_if(
            boolean: $session === null || $session->student_id !== auth()->id(),
            code: Response::HTTP_FORBIDDEN,
        );

        return $session;
    }

    /**
     * Задача должна принадлежать именно этой сессии — иначе 404 (в пределах сессии её нет).
     */
    private function sessionTaskOrFail(Session $session, string $taskId): SessionTask
    {
        return $session->tasks()->whereKey($taskId)->firstOrFail();
    }
}
