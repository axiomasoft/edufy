<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm;

use Clubs\Application\Membership\ClubMembershipWriter;
use Clubs\Domain\Fsm\Guards\ClubMembershipGuard;
use Clubs\Domain\Fsm\Policies\ClubMembershipPolicy;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedTransition;

final readonly class ClubMembershipMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'club.request', from: '[*]', to: 'pending',
            guard: fn (array $p): bool => app(ClubMembershipGuard::class)->invokedByMembershipService() && app(ClubMembershipGuard::class)->request($p),
            policy: fn (?string $a, array $p): bool => app(ClubMembershipPolicy::class)->request($a, $p),
            action: fn (array $p, ?string $a): string => app(ClubMembershipWriter::class)->requestAction($p, $a));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $leader = fn (?string $a, array $s): bool => app(ClubMembershipPolicy::class)->leader($a, $s);
        $applicant = fn (?string $a, array $s): bool => app(ClubMembershipPolicy::class)->applicant($a, $s);
        $action = fn (string $kind) => fn (array $s, array $p) => app(ClubMembershipWriter::class)->transitionAction($kind, $s, $p);

        return [
            new NamedTransition(name: 'club.activate', from: ['pending'], to: 'active', guard: fn (array $s): bool => app(ClubMembershipGuard::class)->invokedByMembershipService() && app(ClubMembershipGuard::class)->activate($s), policy: $leader, action: $action('activate')),
            new NamedTransition(name: 'club.reject', from: ['pending'], to: 'rejected', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: $leader, action: $action('reject')),
            new NamedTransition(name: 'club.withdraw', from: ['pending'], to: 'left', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: $applicant, action: $action('withdraw')),
            new NamedTransition(name: 'club.leave', from: ['active'], to: 'left', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: $applicant, action: $action('leave')),
            new NamedTransition(name: 'club.remove', from: ['pending', 'active'], to: 'removed', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: $leader, action: $action('remove')),
            new NamedTransition(name: 'club.close_by_process', from: ['pending', 'active'], to: 'left', guard: fn (): bool => app(ClubMembershipGuard::class)->invokedByMembershipService(), policy: fn (?string $a): bool => $a === null, action: $action('close')),
        ];
    }
}
