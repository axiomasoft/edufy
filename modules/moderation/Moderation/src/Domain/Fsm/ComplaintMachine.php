<?php

declare(strict_types=1);

namespace Moderation\Domain\Fsm;

use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;
use Moderation\Application\Processes\SanctionsProcessHandler;
use Moderation\Domain\Fsm\Guards\SanctionsGuard;
use Moderation\Domain\Fsm\Policies\SanctionsPolicy;

final readonly class ComplaintMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'sanctions.report',
            from: '[*]',
            to: 'open',
            guard: $this->guardReport(...),
            policy: $this->policyReport(...),
            action: $this->actionReport(...),
        );
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'sanctions.take_in_review', from: ['open'], to: 'in_review', guard: fn (): bool => true, policy: fn ($a, $s, $p): bool => $this->policyReviewer('sanctions.take_in_review', $a, $s, $p), action: fn (): null => null),
            new NamedTransition(name: 'sanctions.dismiss', from: ['in_review'], to: 'dismissed', guard: fn (): bool => true, policy: fn ($a, $s, $p): bool => $this->policyReviewer('sanctions.dismiss', $a, $s, $p), action: $this->actionDismiss(...)),
            new NamedTransition(name: 'sanctions.resolve_no_sanction', from: ['in_review'], to: 'resolved', guard: fn (): bool => true, policy: fn ($a, $s, $p): bool => $this->policyReviewer('sanctions.resolve_no_sanction', $a, $s, $p), action: $this->actionResolveNoSanction(...)),
            new NamedTransition(name: 'sanctions.resolve_with_sanction', from: ['in_review'], to: 'resolved', guard: fn (): bool => true, policy: fn ($a, $s, $p): bool => $this->policyReviewer('sanctions.resolve_with_sanction', $a, $s, $p), action: $this->actionResolveWithSanction(...)),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function guardReport(array $payload): bool
    {
        return app(SanctionsGuard::class)->reportTargetIsTeacher(payload: $payload);
    }

    /** @param array<string, mixed> $payload */
    private function policyReport(?string $actorId, array $payload): bool
    {
        return app(SanctionsPolicy::class)->reporter(actorId: $actorId, payload: $payload);
    }

    /** @param array<string, mixed> $payload */
    private function actionReport(array $payload, ?string $actorId): string
    {
        return app(SanctionsProcessHandler::class)->reportAction(payload: $payload, actorId: $actorId);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function policyReviewer(string $edge, ?string $actorId, array $subject, array $payload = []): bool
    {
        return app(SanctionsPolicy::class)->schoolReviewer(actorId: $actorId, subject: $subject, edge: $edge, payload: $payload)
            || app(SanctionsPolicy::class)->platformModerator(actorId: $actorId, subject: $subject, payload: $payload, edge: $edge);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionDismiss(array $subject, array $payload): null
    {
        app(SanctionsProcessHandler::class)->dismissAction(subject: $subject, payload: $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionResolveNoSanction(array $subject, array $payload): null
    {
        app(SanctionsProcessHandler::class)->resolveNoSanctionAction(subject: $subject, payload: $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionResolveWithSanction(array $subject, array $payload): string
    {
        return app(SanctionsProcessHandler::class)->resolveWithSanctionAction(subject: $subject, payload: $payload);
    }
}
