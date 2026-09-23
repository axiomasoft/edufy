<?php

declare(strict_types=1);

namespace AiCore\Application\Jobs;

use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Platform\Contracts\SettingsPort;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class SweepIdleSessionsJob
{
    public function __construct(
        private SettingsPort $settings,
        private StateMachinePort $machines,
        private TenantContext $tenant,
    ) {}

    public function sweep(string $schoolId): int
    {
        return $this->tenant->runForSchool(schoolId: $schoolId, operation: function () use ($schoolId): int {
            $minutes = $this->settings->resolve(
                key: 'ai.session_idle_timeout_minutes',
                scopeIds: ['school' => $schoolId],
            );
            if (! is_int($minutes) || $minutes < 1) {
                return 0;
            }

            $count = 0;
            AiSession::query()
                ->where('status', AiSessionStatus::Active->value)
                ->where('updated_at', '<=', now()->subMinutes($minutes))
                ->orderBy('id')
                ->chunkById(100, function ($sessions) use (&$count): void {
                    foreach ($sessions as $session) {
                        $current = AiSession::query()->whereKey($session->id)->first();
                        if ($current === null || $current->status !== AiSessionStatus::Active) {
                            continue;
                        }

                        $this->machines->fire(
                            edge: 'session.expire',
                            subjectType: 'ai_session',
                            subjectId: (string) $current->id,
                            actorId: null,
                            payload: ['actor_id' => null, 'reason' => 'idle_timeout'],
                        );
                        $count++;
                    }
                });

            return $count;
        });
    }
}
