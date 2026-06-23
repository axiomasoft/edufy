<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\KnowledgeMapResource;
use App\Models\User\User;
use App\Repositories\KnowledgeMap\KnowledgeMapReadRepository;
use App\Support\Authorization\GuardianGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Карта знаний ученика (read-only). Видит сам ученик (student_id == auth) либо связанный
 * опекун (GuardianGuard по parent_links); чужой → 403 NOT_GUARDIAN, гость → 401 (auth-мидлвар).
 * Пустая карта отдаётся как {data:[]} (не 404). Поля персистнутые — ничего не вычисляется.
 */
final class KnowledgeMapController extends Controller
{
    public function __construct(
        private readonly GuardianGuard $guardianGuard,
    ) {}

    public function index(
        Request $request,
        string $student,
        KnowledgeMapReadRepository $knowledgeMaps,
    ): AnonymousResourceCollection {
        $user = $this->user($request);

        // Сам ученик читает свою карту без проверки опекунства; иначе требуется связь parent_links.
        if ((string) $user->getKey() !== $student) {
            $this->guardianGuard->ensureGuardianOf(parent: $user, studentId: $student);
        }

        return KnowledgeMapResource::collection(
            $knowledgeMaps->listForStudent($student),
        );
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
