<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Session\EndSessionAction;
use App\Actions\Session\StartSessionAction;
use App\Dto\Actions\Session\StartSessionCommand;
use App\Guards\AppGuard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Session\StartSessionRequest;
use App\Http\Resources\SessionDetailResource;
use App\Http\Resources\SessionEndResource;
use App\Http\Resources\SessionHistoryItemResource;
use App\Http\Resources\SessionResource;
use App\Models\User\User;
use App\Permissions\LessonPermission;
use App\Repositories\Session\SessionReadRepository;
use App\Support\Authorization\GuardianGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

final class SessionController extends Controller
{
    /** Верхняя граница per_page, чтобы клиент не вытянул историю целиком одним запросом. */
    private const int MAX_PER_PAGE = 50;

    private const int DEFAULT_PER_PAGE = 15;

    public function __construct(
        private readonly GuardianGuard $guardianGuard,
    ) {}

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

    /**
     * Чтение состояния/итогов сессии. Видит владелец-ученик (student_id == auth) либо
     * связанный опекун (GuardianGuard по session->student_id). Несуществующая сессия → 404,
     * чужая → 403 NOT_GUARDIAN. Поля итогов — персистнутые, не пересчитываются.
     */
    public function show(
        Request $request,
        string $session,
        SessionReadRepository $sessions,
    ): SessionDetailResource {
        $user = $this->user($request);
        $sessionModel = $sessions->findOrFail($session);

        // Сам ученик-владелец читает без проверки опекунства; иначе нужна связь parent_links.
        if ((string) $user->getKey() !== (string) $sessionModel->student_id) {
            $this->guardianGuard->ensureGuardianOf(parent: $user, studentId: (string) $sessionModel->student_id);
        }

        return SessionDetailResource::make($sessionModel);
    }

    /**
     * История сессий ученика с пагинацией ?page&per_page. Доступна самому ученику либо
     * связанному опекуну; чужой student_id → 403 NOT_GUARDIAN. Ответ — {data, links, meta}
     * (Laravel оборачивает paginated-коллекцию автоматически).
     */
    public function index(
        Request $request,
        string $student,
        SessionReadRepository $sessions,
    ): AnonymousResourceCollection {
        $user = $this->user($request);

        // Сам ученик читает свою историю без проверки опекунства; иначе требуется связь.
        if ((string) $user->getKey() !== $student) {
            $this->guardianGuard->ensureGuardianOf(parent: $user, studentId: $student);
        }

        $history = $sessions->paginateForStudent(
            studentId: $student,
            perPage: $this->perPage($request),
        );

        return SessionHistoryItemResource::collection($history);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    /**
     * Нормализует ?per_page: положительное целое, не выше потолка; иначе дефолт.
     */
    private function perPage(Request $request): int
    {
        $perPage = (int) $request->integer('per_page', self::DEFAULT_PER_PAGE);

        if ($perPage < 1) {
            return self::DEFAULT_PER_PAGE;
        }

        return min($perPage, self::MAX_PER_PAGE);
    }
}
