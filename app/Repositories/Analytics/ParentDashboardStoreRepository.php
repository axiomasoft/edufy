<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Enums\Analytics\DashboardType;
use App\Models\Analytics\ParentDashboard;

/**
 * Write-side родительского дашборда (read-model). Транзакцией не владеет — работает внутри
 * транзакции Action (GenerateSessionReportAction). Идемпотентность гарантирует updateOrCreate
 * по ключу (student_id, dashboard_type): повторный прогон отчёта обновляет ту же строку,
 * а не плодит дубль.
 *
 * Кладём ТОЛЬКО реально существующие колонки таблицы и только структурные счётчики —
 * никакого сырого LLM-текста/ПД (anti-exfiltration).
 */
final readonly class ParentDashboardStoreRepository
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function upsertForStudent(
        string $studentId,
        DashboardType $type,
        array $attributes,
    ): ParentDashboard {
        return ParentDashboard::query()->updateOrCreate(
            attributes: [
                'student_id' => $studentId,
                'dashboard_type' => $type,
            ],
            values: $attributes,
        );
    }
}
