<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm;

use Clubs\Application\Membership\ClubMembershipWriter;
use Clubs\Domain\Fsm\Guards\ClubMembershipGuard;
use Clubs\Domain\Fsm\Policies\ClubMembershipPolicy;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class ClubMembershipMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'club.request', from: '[*]', to: 'pending',
            guard: $this->guardRequest(...),
            policy: $this->policyRequest(...),
            action: $this->actionRequest(...));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'club.activate', from: ['pending'], to: 'active', guard: $this->guardActivate(...), policy: fn (?string $a, array $s, array $p): bool => app(ClubMembershipPolicy::class)->leader($a, $s, $p, 'club.activate'), action: $this->actionActivate(...)),
            new NamedTransition(name: 'club.reject', from: ['pending'], to: 'rejected', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: fn (?string $a, array $s, array $p): bool => app(ClubMembershipPolicy::class)->leader($a, $s, $p, 'club.reject'), action: $this->actionReject(...)),
            new NamedTransition(name: 'club.withdraw', from: ['pending'], to: 'left', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: fn (?string $a, array $s, array $p): bool => app(ClubMembershipPolicy::class)->applicant($a, $s, $p, 'club.withdraw'), action: $this->actionWithdraw(...)),
            new NamedTransition(name: 'club.leave', from: ['active'], to: 'left', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: fn (?string $a, array $s, array $p): bool => app(ClubMembershipPolicy::class)->applicant($a, $s, $p, 'club.leave'), action: $this->actionLeave(...)),
            new NamedTransition(name: 'club.remove', from: ['pending', 'active'], to: 'removed', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: fn (?string $a, array $s, array $p): bool => app(ClubMembershipPolicy::class)->leader($a, $s, $p, 'club.remove'), action: $this->actionRemove(...)),
            new NamedTransition(name: 'club.close_by_process', from: ['pending', 'active'], to: 'left', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: fn (?string $a): bool => $a === null, action: $this->actionClose(...)),
        ];
    }

    /** @param array<string, mixed> $payload */
    private function guardRequest(array $payload): bool
    {
        return app(ClubMembershipGuard::class)->invokedByMembershipService() && app(ClubMembershipGuard::class)->request($payload);
    }

    /** @param array<string, mixed> $payload */
    private function policyRequest(?string $actorId, array $payload): bool
    {
        return app(ClubMembershipPolicy::class)->request($actorId, $payload);
    }

    /** @param array<string, mixed> $payload */
    private function actionRequest(array $payload, ?string $actorId): string
    {
        return app(ClubMembershipWriter::class)->requestAction($payload, $actorId);
    }

    /** @param array<string, mixed> $subject */
    private function guardActivate(array $subject, array $payload): bool
    {
        return app(ClubMembershipGuard::class)->invokedByMembershipService() && app(ClubMembershipGuard::class)->activate($subject, $payload);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionActivate(array $subject, array $payload): null
    {
        app(ClubMembershipWriter::class)->transitionAction('activate', $subject, $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionReject(array $subject, array $payload): null
    {
        app(ClubMembershipWriter::class)->transitionAction('reject', $subject, $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionWithdraw(array $subject, array $payload): null
    {
        app(ClubMembershipWriter::class)->transitionAction('withdraw', $subject, $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionLeave(array $subject, array $payload): null
    {
        app(ClubMembershipWriter::class)->transitionAction('leave', $subject, $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionRemove(array $subject, array $payload): null
    {
        app(ClubMembershipWriter::class)->transitionAction('remove', $subject, $payload);

        return null;
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function actionClose(array $subject, array $payload): null
    {
        app(ClubMembershipWriter::class)->transitionAction('close', $subject, $payload);

        return null;
    }
}
