<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Lesson\CancelLessonAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lesson\CancelLessonRequest;
use App\Http\Resources\LessonCancelResource;
use App\Models\User\User;
use App\Repositories\Lesson\LessonReadRepository;
use App\Support\Authorization\GuardianGuard;
use Illuminate\Http\JsonResponse;

final class LessonController extends Controller
{
    public function __construct(
        private readonly GuardianGuard $guardianGuard,
    ) {}

    /**
     * Отмена урока родителем-опекуном ученика. Несуществующий урок → 404 (findOrFail),
     * не опекун ученика → 403 NOT_GUARDIAN, гость → 401 (auth-middleware). Недопустимый переход
     * по графу LessonStatus (урок уже завершён/пропущен/отменён) → 422. FSM-переход, проставление
     * причины и запись lifecycle-события — в CancelLessonAction.
     */
    public function cancel(
        CancelLessonRequest $request,
        string $lesson,
        LessonReadRepository $lessons,
        CancelLessonAction $action,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $lessonModel = $lessons->findOrFail($lesson);

        // Барьер против IDOR: отменить урок может только опекун его ученика, иначе 403.
        $this->guardianGuard->ensureGuardianOf(
            parent: $user,
            studentId: (string) $lessonModel->student_id,
        );

        $cancelled = $action->execute(
            lesson: $lessonModel,
            missedComment: $request->missedComment(),
        );

        return LessonCancelResource::make($cancelled)->response();
    }
}
