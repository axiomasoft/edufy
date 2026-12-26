<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Validation\ValidationException;
use LogicException;

final readonly class InteractiveConsentGate
{
    public const string BASE_TYPE = 'personal_data';

    public function __construct(
        private ResolveConsentCeiling|false|null $ceiling = null,
        private ConsentService|false|null $consents = null,
        private SchoolMembershipReader|false|null $memberships = null,
        private StateMachinePort|false|null $machines = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    public function assertBaseConsent(string $studentId, string $schoolId): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.consent.interactiveconsentgate.assertBaseConsent', 'ai');
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);
        $consent = RuntimeOwnerAdmission::resolveCollaborator($this->consents, ConsentService::class)->current(
            studentId: $studentId,
            type: self::BASE_TYPE,
            scope: ConsentScope::School,
            schoolId: $schoolId,
        );

        if ($consent === null || ! $consent->granted) {
            throw ValidationException::withMessages([
                'consent' => ['Для интерактивной сессии требуется действующее базовое согласие.'],
            ]);
        }
    }

    public function assertVoiceProcessing(string $studentId): void
    {
        if (! RuntimeOwnerAdmission::resolveCollaborator($this->ceiling, ResolveConsentCeiling::class)->voiceGranted(studentId: $studentId)) {
            throw ValidationException::withMessages([
                'consent' => ['Для голосового режима требуется согласие voice_processing.'],
            ]);
        }
    }

    public function maximumMode(string $studentId, string $schoolId): RealtimeMediaMode
    {
        TenantKey::assertColumn(RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class), $schoolId);

        return RuntimeOwnerAdmission::resolveCollaborator($this->ceiling, ResolveConsentCeiling::class)->maximum(studentId: $studentId);
    }

    public function enforceActive(string $studentId): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.consent.interactiveconsentgate.enforceActive', 'ai');
        $ceiling = RuntimeOwnerAdmission::resolveCollaborator($this->ceiling, ResolveConsentCeiling::class)->maximum(studentId: $studentId);

        foreach (RuntimeOwnerAdmission::resolveCollaborator($this->memberships, SchoolMembershipReader::class)->schoolIds(userId: $studentId) as $schoolId) {
            RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($studentId, $ceiling): void {
                $sessions = AiSession::query()
                    ->where(column: 'student_id', operator: '=', value: $studentId)
                    ->where(column: 'status', operator: '=', value: AiSessionStatus::Active->value)
                    ->get();

                foreach ($sessions as $session) {
                    $this->degradeToCeiling(session: $session, ceiling: $ceiling);
                }
            });
        }
    }

    private function degradeToCeiling(AiSession $session, RealtimeMediaMode $ceiling): void
    {
        RuntimeOwnerAdmission::requireFor('ai.application.interactive.consent.interactiveconsentgate.degradeToCeiling', 'ai');
        $mode = $session->realtime_media_mode;
        $guard = 0;

        while ($mode !== null && $mode->rank() > $ceiling->rank()) {
            if ($guard === 3) {
                throw new LogicException('Потолок согласия не достигнут за соседние ступени.');
            }

            $edge = MediaModeMachine::degradeEdge(from: $mode);
            if ($edge === null) {
                throw new LogicException('У текущего медиа-режима нет соседней нижней ступени.');
            }

            RuntimeOwnerAdmission::resolveCollaborator($this->machines, StateMachinePort::class)->fire(
                edge: $edge,
                subjectType: 'ai_session_media',
                subjectId: $session->id,
                actorId: null,
            );
            $session->refresh();
            $mode = $session->realtime_media_mode;
            $guard++;
        }
    }
}
