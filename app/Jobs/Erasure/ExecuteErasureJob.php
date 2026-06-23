<?php

declare(strict_types=1);

namespace App\Jobs\Erasure;

use App\Actions\Erasure\ExecuteErasureAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Асинхронный каскад Right-to-Erasure (BRD §7.4). Ставится в очередь срезом приёма запроса
 * на стирание (erasure-accept) и делегирует всю доменную логику ExecuteErasureAction.
 *
 * Несёт лишь student_id (а не модель) — чтобы перезапуск уже частично отработавшего Job
 * был корректным: Action сам идемпотентно резолвит актуальное состояние ученика.
 */
final class ExecuteErasureJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $studentId,
    ) {}

    public function handle(ExecuteErasureAction $action): void
    {
        $action->execute(studentId: $this->studentId);
    }
}
