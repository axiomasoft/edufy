<?php

declare(strict_types=1);

namespace App\Dto\Report\View;

/**
 * Структурная сводка завершённой сессии для пост-сессионного отчёта родителю.
 * Только персистнутые счётчики (те же поля, что отдаёт reports-read /latest) — ни одного
 * сырого LLM-поля, транскрипта, имени или email. Anti-exfiltration by design.
 */
final readonly class SessionMetrics
{
    public function __construct(
        public int $durationSec,
        public int $tasksTotal,
        public int $tasksCompleted,
        public int $hintRequests,
    ) {}
}
