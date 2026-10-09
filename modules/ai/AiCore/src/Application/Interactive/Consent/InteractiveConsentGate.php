<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Application\Ports\Identity\SchoolMembershipReader;
use Illuminate\Validation\ValidationException;
use LogicException;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;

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
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.consent.interactiveconsentgate.assertBaseConsent');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($schoolId);
        $consent = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->consents, \AiCore\Application\Ports\Identity\ConsentService::class)->current(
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
        if (! \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->ceiling, \AiCore\Application\Interactive\Consent\ResolveConsentCeiling::class)->voiceGranted(studentId: $studentId)) {
            throw ValidationException::withMessages([
                'consent' => ['Для голосового режима требуется согласие voice_processing.'],
            ]);
        }
    }

    public function maximumMode(string $studentId, string $schoolId): RealtimeMediaMode
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->assertSchool($schoolId);

        return \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->ceiling, \AiCore\Application\Interactive\Consent\ResolveConsentCeiling::class)->maximum(studentId: $studentId);
    }

    public function enforceActive(string $studentId): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.consent.interactiveconsentgate.enforceActive');
        $ceiling = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->ceiling, \AiCore\Application\Interactive\Consent\ResolveConsentCeiling::class)->maximum(studentId: $studentId);

        foreach (\AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->memberships, \AiCore\Application\Ports\Identity\SchoolMembershipReader::class)->schoolIds(userId: $studentId) as $schoolId) {
            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class)->runForSchool(
                schoolId: $schoolId,
                operation: function () use ($studentId, $ceiling): void {
                    $sessions = AiSession::query()
                        ->where(column: 'student_id', operator: '=', value: $studentId)
                        ->where(column: 'status', operator: '=', value: AiSessionStatus::Active->value)
                        ->get();

                    foreach ($sessions as $session) {
                        $this->degradeToCeiling(session: $session, ceiling: $ceiling);
                    }
                },
            );
        }
    }

    private function degradeToCeiling(AiSession $session, RealtimeMediaMode $ceiling): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.interactive.consent.interactiveconsentgate.degradeToCeiling');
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

            \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->machines, \Edufy\Kernel\StateMachine\StateMachinePort::class)->fire(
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
