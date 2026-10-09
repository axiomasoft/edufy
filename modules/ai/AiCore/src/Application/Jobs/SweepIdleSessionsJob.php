<?php

declare(strict_types=1);

namespace AiCore\Application\Jobs;

use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class SweepIdleSessionsJob
{
    public function __construct(
        private SettingsPort|false|null $settings = null,
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function sweep(string $schoolId): int
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.jobs.sweepidlesessionsjob.sweep');
        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(schoolId: $schoolId, operation: function () use ($schoolId): int {
            $minutes = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \AiCore\Application\Ports\Platform\SettingsPort::class)->resolve(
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

                        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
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
