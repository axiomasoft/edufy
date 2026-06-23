<?php

declare(strict_types=1);

namespace App\Actions\Report;

use App\Dto\Report\View\SessionMetrics;
use App\Enums\Analytics\DashboardType;
use App\Models\AI\Session;
use App\Models\Analytics\ParentDashboard;
use App\Repositories\Analytics\ParentDashboardStoreRepository;
use App\Repositories\Report\ReportReadRepository;
use Illuminate\Support\Facades\DB;

/**
 * Пост-сессионный отчёт: по завершённой ИИ-сессии собирает структурную сводку и upsert'ит её в
 * родительский дашборд ученика (read-model parent_dashboards).
 *
 * Инварианты:
 *  1. Anti-exfiltration: в дашборд идут ТОЛЬКО персистнутые структурные счётчики
 *     (duration_sec, tasks_total, tasks_completed, hint_requests) — никакого сырого LLM-текста,
 *     транскрипта, имени или email. Сводка last_summary — машинная строка из одних цифр.
 *  2. Идемпотентность: ключ дашборда — (student_id, dashboard_type); повторный прогон по той же
 *     сессии/ученику обновляет ту же строку через updateOrCreate, второй ряд не появляется.
 *  3. Без опекуна (parent_links) строку не создаём — parent_id у дашборда NOT NULL FK.
 *
 * Состав дашборда в MVP-ТЗ строго не задан → разумный дефолт: сводка ПОСЛЕДНЕЙ сессии
 * (last_lesson_at + структурные счётчики в last_summary). Тип дашборда — Tutoring (ИИ-репетитор).
 */
final readonly class GenerateSessionReportAction
{
    private const DashboardType DASHBOARD_TYPE = DashboardType::Tutoring;

    public function __construct(
        private ReportReadRepository $reports,
        private ParentDashboardStoreRepository $dashboards,
    ) {}

    /**
     * @return ParentDashboard|null null — у ученика нет связанного опекуна (дашборд некому строить)
     */
    public function execute(Session $session): ?ParentDashboard
    {
        $parentId = $this->reports->dashboardGuardianId($session->student_id);

        if ($parentId === null) {
            return null;
        }

        $metrics = $this->reports->sessionMetrics($session);

        return DB::transaction(fn (): ParentDashboard => $this->dashboards->upsertForStudent(
            studentId: $session->student_id,
            type: self::DASHBOARD_TYPE,
            attributes: [
                'parent_id' => $parentId,
                'last_lesson_at' => $session->ended_at,
                'last_summary' => $this->structuralSummary($metrics),
            ],
        ));
    }

    /**
     * Машинная сводка из одних структурных счётчиков — НЕ человекочитаемый LLM-текст и не ПД.
     * Формат стабилен для парсинга фронтом дашборда.
     */
    private function structuralSummary(SessionMetrics $metrics): string
    {
        return sprintf(
            'duration_sec=%d; tasks=%d/%d; hint_requests=%d',
            $metrics->durationSec,
            $metrics->tasksCompleted,
            $metrics->tasksTotal,
            $metrics->hintRequests,
        );
    }
}
