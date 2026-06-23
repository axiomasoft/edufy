<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Consent\RecordConsentAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Consent\StoreConsentRequest;
use App\Http\Resources\ConsentResource;
use App\Http\Resources\ConsentStateResource;
use App\Models\Identity\Consent;
use App\Models\User\User;
use App\Support\Authorization\GuardianGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Согласия ребёнка под управлением родителя-опекуна (ФЗ-152). Любой метод сперва проверяет
 * через GuardianGuard, что у текущего родителя есть связь именно с этим учеником, —
 * иначе 403 NOT_GUARDIAN (защита от IDOR).
 */
final class ConsentController extends Controller
{
    public function __construct(
        private readonly GuardianGuard $guardianGuard,
    ) {}

    /**
     * Текущее состояние согласий: по одной (последней) записи на каждый существующий тип.
     */
    public function index(Request $request, string $student): AnonymousResourceCollection
    {
        $parent = $this->parent($request);
        $this->guardianGuard->ensureGuardianOf(parent: $parent, studentId: $student);

        // DISTINCT ON (type) + сортировка granted_at DESC, seq DESC => latest-per-type одним
        // запросом. seq — детерминированный тайбрейкер: при совпадении granted_at до микросекунды
        // (grant+revoke в одну секунду) «последней» гарантированно станет позже вставленная строка.
        $states = Consent::query()
            ->where('student_id', $student)
            ->orderBy('type')
            ->orderByDesc('granted_at')
            ->orderByDesc('seq')
            ->distinct('type')
            ->get();

        return ConsentStateResource::collection($states);
    }

    /**
     * Append-only выдача/отзыв: всегда новая строка idt_consents, существующие не меняются.
     */
    public function store(
        StoreConsentRequest $request,
        string $student,
        RecordConsentAction $recordConsent,
    ): JsonResponse {
        $parent = $this->parent($request);
        $this->guardianGuard->ensureGuardianOf(parent: $parent, studentId: $student);

        $consent = $recordConsent->handle(
            parent: $parent,
            studentId: $student,
            type: $request->consentType(),
            granted: $request->isGranted(),
            policyVersion: $request->policyVersion(),
            ip: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return ConsentResource::make($consent)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    private function parent(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
