<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Consent;

use AiCore\Domain\Sessions\Enums\AiSessionStatus;
use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use AiCore\Domain\Sessions\StateMachines\MediaModeMachine;
use Identity\Contracts\ConsentScope;
use Identity\Contracts\ConsentService;
use Identity\Contracts\SchoolMembershipReader;
use Illuminate\Validation\ValidationException;
use LogicException;
use Platform\Contracts\StateMachinePort;
use Platform\Contracts\TenantContext;

final readonly class InteractiveConsentGate
{
    public const string BASE_TYPE = 'personal_data';

    public function __construct(
        private ResolveConsentCeiling $ceiling,
        private ConsentService $consents,
        private SchoolMembershipReader $memberships,
        private StateMachinePort $machines,
        private TenantContext $tenant,
    ) {}

    public function assertBaseConsent(string $studentId, string $schoolId): void
    {
        $this->tenant->assertSchool($schoolId);
        $consent = $this->consents->current(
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
        if (! $this->ceiling->voiceGranted(studentId: $studentId)) {
            throw ValidationException::withMessages([
                'consent' => ['Для голосового режима требуется согласие voice_processing.'],
            ]);
        }
    }

    public function maximumMode(string $studentId, string $schoolId): RealtimeMediaMode
    {
        $this->tenant->assertSchool($schoolId);

        return $this->ceiling->maximum(studentId: $studentId);
    }

    public function enforceActive(string $studentId): void
    {
        $ceiling = $this->ceiling->maximum(studentId: $studentId);

        foreach ($this->memberships->schoolIds(userId: $studentId) as $schoolId) {
            $this->tenant->runForSchool(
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

            $this->machines->fire(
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
