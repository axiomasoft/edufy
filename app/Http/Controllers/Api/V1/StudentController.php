<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Student\CreateStudentAction;
use App\Dto\Actions\Student\CreateStudentCommand;
use App\Guards\AppGuard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Student\StoreStudentRequest;
use App\Http\Resources\StudentResource;
use App\Models\User\User;
use App\Permissions\StudentPermission;
use App\Repositories\Student\StudentReadRepository;
use App\Support\Authorization\GuardianGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Профиль ученика (US-001). Заведение профиля — право родителя (StudentPermission::Create через
 * роль parent). Чтение конкретного профиля доступно опекуну-владельцу (связь parent_links) либо
 * самому ученику; иначе 403 NOT_GUARDIAN (защита от IDOR).
 */
final class StudentController extends Controller
{
    public function __construct(
        private readonly GuardianGuard $guardianGuard,
    ) {}

    /**
     * Заведение профиля ученика родителем: User + idt_student_profiles (1:1) + idt_parent_links.
     */
    public function store(StoreStudentRequest $request, CreateStudentAction $action): JsonResponse
    {
        $parent = $this->user($request);

        // Право заведения ученика даёт роль parent (через AzGuard). Без неё — 403.
        if (! $parent->can(AppGuard::permission(StudentPermission::Create))) {
            abort(Response::HTTP_FORBIDDEN);
        }

        $profile = $action->execute(new CreateStudentCommand(
            parent: $parent,
            name: $request->studentName(),
            email: $request->studentEmail(),
            relation: $request->relation(),
            grade: $request->grade(),
            schoolId: $request->schoolId(),
            regionId: $request->regionId(),
        ));

        return StudentResource::make($profile)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Чтение профиля: опекун-владелец либо сам ученик.
     */
    public function show(Request $request, StudentReadRepository $students, string $student): StudentResource
    {
        $user = $this->user($request);

        // Сам ученик читает свой профиль без проверки опекунства; иначе требуется связь parent_links.
        if ((string) $user->getKey() !== $student) {
            $this->guardianGuard->ensureGuardianOf(parent: $user, studentId: $student);
        }

        $profile = $students->findProfile($student);

        if ($profile === null) {
            abort(Response::HTTP_NOT_FOUND);
        }

        return StudentResource::make($profile);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
