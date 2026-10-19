<?php

declare(strict_types=1);

namespace Moderation\Domain\Fsm;

use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;
use Moderation\Application\Processes\SanctionsProcessHandler;
use Moderation\Domain\Enums\AppealStatus;
use Moderation\Domain\Fsm\Guards\SanctionsGuard;
use Moderation\Domain\Fsm\Policies\SanctionsPolicy;

final readonly class AppealMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'sanctions.appeal_submit',
            from: '[*]',
            to: 'submitted',
            guard: $this->guardAppealSubmit(...),
            policy: $this->policyAppealSubmit(...),
            action: $this->actionAppealSubmit(...),
        );
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'sanctions.appeal_take_in_review', from: ['submitted'], to: 'under_review', guard: fn (): bool => true, policy: $this->policyAppealReviewer(...), action: fn (): null => null),
            new NamedTransition(name: 'sanctions.appeal_uphold', from: ['under_review'], to: 'upheld', guard: fn (): bool => true, policy: $this->policyAppealReviewer(...), action: $this->actionAppealUphold(...)),
            new NamedTransition(name: 'sanctions.appeal_overturn', from: ['under_review'], to: 'overturned', guard: fn (): bool => true, policy: $this->policyAppealReviewer(...), action: $this->actionAppealOverturn(...)),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function guardAppealSubmit(array $payload): bool
    {
        return app(SanctionsGuard::class)->canSubmitAppeal(payload: $payload);
    }

    /** @param array<string, mixed> $payload */
    private function policyAppealSubmit(?string $actorId, array $payload): bool
    {
        return app(SanctionsPolicy::class)->teacherSubject(actorId: $actorId, subject: ['sanction_id' => $payload['sanction_id'] ?? null]) && $actorId !== null;
    }

    /** @param array<string, mixed> $payload */
    private function actionAppealSubmit(array $payload, ?string $actorId): string
    {
        return app(SanctionsProcessHandler::class)->appealSubmit(payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $subject */
    private function policyAppealReviewer(?string $actorId, array $subject): bool
    {
        return app(SanctionsPolicy::class)->appealReviewer(actorId: $actorId, subject: $subject);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionAppealUphold(array $subject, array $payload): null
    {
        app(SanctionsProcessHandler::class)->appealResolveAction(subject: $subject, payload: $payload, status: AppealStatus::Upheld);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionAppealOverturn(array $subject, array $payload): null
    {
        app(SanctionsProcessHandler::class)->appealOverturnAction(subject: $subject, payload: $payload);

        return null;
    }
}
