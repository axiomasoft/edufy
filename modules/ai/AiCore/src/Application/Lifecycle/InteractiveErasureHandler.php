<?php

declare(strict_types=1);

namespace AiCore\Application\Lifecycle;

use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use LogicException;
use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;

/** Стирает person-level производные сессии и сохраняет агрегат расхода в ai_tasks (D108). */
final readonly class InteractiveErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry|false|null $registry = null) {}

    public static function register(\Edufy\Kernel\Lifecycle\LifecycleRegistrar $registry): void
    {
        $registry->registerErasure(
            contour: 'ai_interactive',
            handler: self::class,
            models: [AiSession::class, AiVlmResult::class],
        );
    }

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.lifecycle.interactiveerasurehandler.erase');
        $counts = [
            'sessions_anonymized' => 0,
            'vlm_derivatives_anonymized' => 0,
            'tasks_retained' => 0,
        ];

        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \AiCore\Application\Ports\Platform\DataLifecycleRegistry::class)->forEachContext(function () use ($subjectUserId, $deadline, &$counts): void {
            if ($deadline !== null && microtime(true) >= $deadline) {
                throw new LogicException('Erasure time budget exhausted; retry.');
            }

            $sessionIds = AiSession::query()
                ->where('student_id', $subjectUserId)
                ->pluck('id');

            $counts['sessions_anonymized'] += AiSession::query()
                ->where('student_id', $subjectUserId)
                ->update([
                    'attention_avg' => null,
                ]);

            if ($sessionIds->isNotEmpty()) {
                $counts['vlm_derivatives_anonymized'] += AiVlmResult::query()
                    ->whereIn('ai_session_id', $sessionIds)
                    ->update([
                        'recognized_text' => null,
                        'raw_response' => null,
                        'image_hash' => null,
                        'current_step' => null,
                        'errors' => null,
                    ]);
            }

            $counts['tasks_retained'] += AiTask::query()
                ->where('student_id', $subjectUserId)
                ->count();
        });

        return new ErasureReport(action: 'anonymize', counts: $counts);
    }
}
