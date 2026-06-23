<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Crisis\ReviewCrisisEventAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Crisis\ReviewCrisisEventRequest;
use App\Http\Resources\CrisisEventResource;
use App\Models\AI\CrisisEvent;
use App\Models\User\User;
use App\Repositories\Crisis\CrisisEventReadRepository;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Админ-ревью кризис-событий (F-SAFE-1). Доступ — только супер-админ платформы (AzGuard-роль
 * super-admin); любой другой залогиненный пользователь получает 403, гость — 401 (auth-middleware).
 * Точечной super-admin-роли в проекте достаточно, поэтому маппинг прямой, без подмены на admin.
 */
final class CrisisEventController extends Controller
{
    private const SUPER_ADMIN_ROLE = 'super-admin';

    /**
     * Очередь ревью. ?reviewed=false (по умолчанию для очереди) — непроверенные события
     * (reviewed_at IS NULL); ?reviewed=true — уже отревьюенные.
     */
    public function index(Request $request, CrisisEventReadRepository $events): AnonymousResourceCollection
    {
        $this->ensureSuperAdmin($request);

        $reviewed = $request->has('reviewed')
            ? $request->boolean('reviewed')
            : null;

        return CrisisEventResource::collection($events->queue(reviewed: $reviewed));
    }

    /**
     * Вынесение вердикта: проставляет review_verdict/reviewed_by/reviewed_at/notes
     * и пишет ровно одну запись audit_log (crisis.reviewed).
     */
    public function review(
        ReviewCrisisEventRequest $request,
        CrisisEvent $crisisEvent,
        ReviewCrisisEventAction $action,
    ): CrisisEventResource {
        $reviewer = $this->ensureSuperAdmin($request);

        $reviewed = $action->execute(
            event: $crisisEvent,
            reviewer: $reviewer,
            verdict: $request->verdict(),
            notes: $request->notes(),
            ip: $request->ip(),
        );

        return CrisisEventResource::make($reviewed);
    }

    private function ensureSuperAdmin(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->hasRole(self::SUPER_ADMIN_ROLE)) {
            abort(Response::HTTP_FORBIDDEN);
        }

        return $user;
    }
}
