<?php

declare(strict_types=1);

namespace Moderation\Domain\Fsm;

use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;
use Moderation\Application\Processes\SanctionsProcessHandler;
use Moderation\Domain\Enums\SanctionStatus;
use Moderation\Domain\Fsm\Guards\SanctionsGuard;
use Moderation\Domain\Fsm\Policies\SanctionsPolicy;

final readonly class SanctionMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'sanctions.issue',
            from: '[*]',
            to: 'active',
            guard: $this->guardIssue(...),
            policy: $this->policyIssue(...),
            action: $this->actionIssue(...),
        );
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'sanctions.expire', from: ['active'], to: 'expired', guard: $this->guardExpire(...), policy: fn (?string $a, array $s, array $p): bool => app(SanctionsPolicy::class)->system(actorId: $a, subject: $s, payload: $p), action: $this->actionExpire(...), after: $this->afterExpire(...)),
            new NamedTransition(name: 'sanctions.revoke', from: ['active'], to: 'revoked', guard: fn (): bool => true, policy: $this->policyAdmin(...), action: $this->actionRevoke(...), after: $this->afterRevoke(...)),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function guardIssue(array $payload): bool
    {
        return app(SanctionsGuard::class)->linkedReportHasSanctionResolution(payload: $payload);
    }

    /** @param array<string, mixed> $payload */
    private function policyIssue(?string $actorId, array $payload): bool
    {
        return app(SanctionsPolicy::class)->issueSanction(actorId: $actorId, payload: $payload);
    }

    /** @param array<string, mixed> $payload */
    private function actionIssue(array $payload, ?string $actorId): string
    {
        return app(SanctionsProcessHandler::class)->issueAction(payload: $payload, actorId: $actorId);
    }

    /** @param array<string, mixed> $subject */
    private function guardExpire(array $subject): bool
    {
        return app(SanctionsGuard::class)->canExpire(subject: $subject);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function policyAdmin(?string $actorId, array $subject, array $payload = []): bool
    {
        return app(SanctionsPolicy::class)->schoolReviewer(actorId: $actorId, subject: $subject, edge: 'sanctions.revoke', payload: $payload)
            || app(SanctionsPolicy::class)->platformModerator(actorId: $actorId, subject: $subject, payload: $payload, edge: 'sanctions.revoke');
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionExpire(array $subject, array $payload): null
    {
        app(SanctionsProcessHandler::class)->expireAction(subject: $subject, payload: $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionRevoke(array $subject, array $payload): null
    {
        app(SanctionsProcessHandler::class)->revokeAction(subject: $subject, payload: $payload);

        return null;
    }

    private function afterExpire(array $subject, array $payload): void
    {
        app(SanctionsProcessHandler::class)->publishSanctionTransition($subject, $payload, SanctionStatus::Expired);
    }

    private function afterRevoke(array $subject, array $payload): void
    {
        app(SanctionsProcessHandler::class)->publishSanctionTransition($subject, $payload, SanctionStatus::Revoked);
    }
}
