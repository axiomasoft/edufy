<?php

declare(strict_types=1);

namespace AiCore\Application\Lifecycle;

use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Domain\Models\AiTask;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\Models\AiVlmResult;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Стирает person-level производные сессии и сохраняет агрегат расхода в ai_tasks (D108). */
final readonly class InteractiveErasureHandler implements ErasureHandler
{
    public function __construct(private DataLifecycleRegistry|false|null $registry = null) {}

    public static function register(LifecycleRegistrar $registry): void
    {
        $registry->registerErasure(
            contour: 'ai_interactive',
            handler: self::class,
            models: [AiSession::class, AiVlmResult::class],
        );
    }

    public function erase(string $subjectUserId, ?float $deadline = null): ErasureReport
    {
        RuntimeOwnerAdmission::requireFor('ai.application.lifecycle.interactiveerasurehandler.erase', 'ai');
        $counts = [
            'sessions_anonymized' => 0,
            'vlm_derivatives_anonymized' => 0,
            'tasks_retained' => 0,
        ];

        RuntimeOwnerAdmission::resolveCollaborator($this->registry, DataLifecycleRegistry::class)->forEachContext(function () use ($subjectUserId, $deadline, &$counts): void {
            if ($deadline !== null && microtime(true) >= $deadline) {
                throw new LogicException('Erasure time budget exhausted; retry.');
            }

            $sessionIds = AiSession::query()
                ->where('student_id', $subjectUserId)
                ->where('school_id', app(TenantContext::class)->key()->storedId())
                ->pluck('id');

            $counts['sessions_anonymized'] += AiSession::query()
                ->where('student_id', $subjectUserId)
                ->where('school_id', app(TenantContext::class)->key()->storedId())
                ->update([
                    'attention_avg' => null,
                    'start_fingerprint' => null,
                    'voice_continuity' => null,
                ]);

            // Advance the same context revision so a pre-erasure edit cannot restore private text.
            AiSession::query()->where('student_id', $subjectUserId)
                ->where('school_id', app(TenantContext::class)->key()->storedId())
                ->whereNotNull('learning_context')->update(['learning_context' => null,
                    'learning_context_revision' => DB::raw('learning_context_revision + 1')]);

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
                ->where('school_id', app(TenantContext::class)->key()->storedId())
                ->count();
        });

        return new ErasureReport(action: 'anonymize', counts: $counts);
    }
}
