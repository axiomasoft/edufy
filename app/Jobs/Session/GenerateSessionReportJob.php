<?php

declare(strict_types=1);

namespace App\Jobs\Session;

use App\Actions\Report\GenerateSessionReportAction;
use App\Repositories\Report\ReportReadRepository;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Генерация пост-сессионного отчёта по завершённой ИИ-сессии. Диспатчится из EndSessionAction
 * только для сессий не короче 3 минут (US-012). Реальной LLM-сводки в MVP нет — собираем
 * СТРУКТУРНУЮ сводку (счётчики сессии) и upsert'им её в родительский дашборд через Action.
 *
 * Сессию ищем по id read-репозиторием уже из очереди (а не сериализуем модель) — на момент
 * исполнения она гарантированно finished. Если её нет (например, стёрта каскадом) — тихо выходим.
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

    public function handle(
        ReportReadRepository $reports,
        GenerateSessionReportAction $generateReport,
    ): void {
        $session = $reports->finishedSession($this->sessionId);

        if ($session === null) {
            return;
        }

        $generateReport->execute($session);
    }
}
