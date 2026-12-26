<?php

declare(strict_types=1);

namespace AiCore\Application\Jobs;

use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;

final readonly class SweepIdleSessionsJob
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function sweep(string $schoolId): int
    {
        RuntimeOwnerAdmission::requireFor('ai.application.jobs.sweepidlesessionsjob.sweep', 'ai');

        return RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId): int {
            $minutes = RuntimeOwnerAdmission::resolveCollaborator($this->settings, SettingsPort::class)->resolve(
                key: 'ai.session_idle_timeout_minutes',
                scopeIds: ['school' => $schoolId],
            );
            if (! is_int($minutes) || $minutes < 1) {
                return 0;
            }

            $count = 0;
            // School read scope also returns platform rows; expire only this school.
            AiSession::query()
                ->where('ai_sessions.school_id', $schoolId)
                ->where('status', AiSessionStatus::Active->value)
                ->where('updated_at', '<=', now()->subMinutes($minutes))
                ->orderBy('id')
                ->chunkById(100, function ($sessions) use (&$count, $schoolId): void {
                    foreach ($sessions as $session) {
                        $current = AiSession::query()->where('ai_sessions.school_id', $schoolId)->whereKey($session->id)->first();
                        if ($current === null || $current->status !== AiSessionStatus::Active) {
                            continue;
                        }

                        RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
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
