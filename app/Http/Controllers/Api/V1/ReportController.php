<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Report\PeriodReportRequest;
use App\Http\Resources\LatestReportResource;
use App\Http\Resources\PeriodReportResource;
use App\Models\User\User;
use App\Repositories\Report\ReportReadRepository;
use App\Support\Authorization\GuardianGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Родительские отчёты ученика (read-only). Видит сам ученик (student_id == auth) либо связанный
 * опекун (GuardianGuard по parent_links); чужой → 403 NOT_GUARDIAN, гость → 401 (auth-мидлвар).
 *
 * Anti-exfiltration: всё строится из персистнутых структурных полей сессий — НИКОГДА не
 * отдаётся сырой LLM-текст/транскрипт/имя/email. Контент LLM здесь не генерируется.
 */
final class ReportController extends Controller
{
    public function __construct(
        private readonly GuardianGuard $guardianGuard,
    ) {}

    /**
     * Сводка последней завершённой сессии. Нет завершённых сессий → 200 {data:null}
     * (родитель ученика без истории — легитимный пустой ответ, не 404).
     */
    public function latest(
        Request $request,
        string $student,
        ReportReadRepository $reports,
    ): JsonResponse {
        $this->authorizeStudentAccess(request: $request, student: $student);

        $session = $reports->latestFinishedSession($student);

        if ($session === null) {
            return new JsonResponse(['data' => null]);
        }

        return LatestReportResource::make($session)->response();
    }

    /**
     * Агрегат за период (?period=week|month, дефолт week). Неподдерживаемый period → 422
     * через PeriodReportRequest.
     */
    public function index(
        PeriodReportRequest $request,
        string $student,
        ReportReadRepository $reports,
    ): JsonResponse {
        $this->authorizeStudentAccess(request: $request, student: $student);

        $summary = $reports->summarizePeriod(
            studentId: $student,
            period: $request->period(),
            now: CarbonImmutable::now(),
        );

        return PeriodReportResource::make($summary)->response();
    }

    /**
     * Сам ученик читает свои отчёты без проверки опекунства; иначе требуется связь parent_links.
     */
    private function authorizeStudentAccess(Request $request, string $student): void
    {
        $user = $this->user($request);

        if ((string) $user->getKey() !== $student) {
            $this->guardianGuard->ensureGuardianOf(parent: $user, studentId: $student);
        }
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
