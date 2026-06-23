<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Erasure\RequestErasureAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Erasure\StoreErasureRequestRequest;
use App\Models\User\User;
use App\Support\Authorization\GuardianGuard;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Приём запроса на удаление ПД ученика (Right-to-Erasure, BRD §7.4). Запросить стирание может
 * только опекун именно этого ученика — иначе 403 NOT_GUARDIAN (GuardianGuard, защита от IDOR).
 */
final class ErasureRequestController extends Controller
{
    public function __construct(
        private readonly GuardianGuard $guardianGuard,
    ) {}

    /**
     * Принимает запрос, фиксирует факт в журнале и ставит каскад стирания в очередь.
     * Стирание необратимо и асинхронно, поэтому ответ — 202 Accepted, а не 200/201.
     */
    public function store(
        StoreErasureRequestRequest $request,
        string $student,
        RequestErasureAction $requestErasure,
    ): JsonResponse {
        /** @var User $parent */
        $parent = $request->user();

        $this->guardianGuard->ensureGuardianOf(parent: $parent, studentId: $student);

        $requestErasure->execute(
            parent: $parent,
            studentId: $student,
            ip: $request->ip(),
        );

        return new JsonResponse(
            data: ['data' => ['status' => 'accepted']],
            status: Response::HTTP_ACCEPTED,
        );
    }
}
