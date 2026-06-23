<?php

declare(strict_types=1);

namespace App\Jobs\Session;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Генерация отчёта по завершённой ИИ-сессии. В MVP — заглушка без реального LLM:
 * фиксируем сам факт постановки в очередь (см. US-012: сессии короче 3 минут отчёт
 * не получают — условие диспатча в EndSessionAction). Тело отчёта подключит отдельный срез.
 */
final class GenerateSessionReportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $sessionId,
    ) {}

    public function handle(): void
    {
        // MVP-заглушка: реальная генерация отчёта (LLM-сводка по сессии) — отдельный срез.
    }
}
