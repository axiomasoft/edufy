<?php

declare(strict_types=1);

namespace Clubs\Domain\Fsm;

use Clubs\Application\Vetting\ClubVettingProcessHandler;
use Clubs\Domain\Fsm\Guards\ClubVettingGuard;
use Clubs\Domain\Fsm\Policies\ClubVettingPolicy;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

/** Все callbacks разрешают текущие scoped bindings при исполнении, а не во время boot. */
final readonly class ClubVettingMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'club_vetting.submit', from: '[*]', to: 'submitted',
            guard: fn (array $p): bool => app(ClubVettingGuard::class)->creation($p),
            policy: fn (?string $a, array $p): bool => app(ClubVettingPolicy::class)->creation(actorId: $a, payload: $p),
            action: fn (array $p, ?string $a): string => app(ClubVettingProcessHandler::class)->submitAction(payload: $p, actorId: $a));
    }

    public function fastTrackCreation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'club_vetting.fast_track_from_existing', from: '[*]', to: 'in_review',
            guard: fn (array $p): bool => app(ClubVettingGuard::class)->fastTrack($p),
            policy: fn (?string $a, array $p): bool => app(ClubVettingPolicy::class)->creation(actorId: $a, payload: $p),
            action: fn (array $p, ?string $a): string => app(ClubVettingProcessHandler::class)->fastTrackAction(payload: $p, actorId: $a));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $system = fn (?string $a, array $s): bool => app(ClubVettingPolicy::class)->system(actorId: $a, subject: $s);
        $reviewer = fn (?string $a, array $s): bool => app(ClubVettingPolicy::class)->reviewer(actorId: $a, subject: $s);
        $applicant = fn (?string $a, array $s): bool => app(ClubVettingPolicy::class)->applicant(actorId: $a, subject: $s);
        $allow = fn (array $p): bool => app(ClubVettingGuard::class)->verdict(payload: $p, verdict: 'allow')
            || ($p['_incomplete'] ?? false) === true && app(ClubVettingGuard::class)->reason($p);

        return [
            new NamedTransition(name: 'club_vetting.start_prescreen', from: ['submitted'], to: 'prescreen', guard: fn (): bool => true, policy: $system, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->startPrescreenAction(subject: $s, payload: $p)),
            new NamedTransition(name: 'club_vetting.prescreen_allow', from: ['prescreen'], to: 'in_review', guard: fn (array $s, array $p): bool => $allow($p) && app(ClubVettingGuard::class)->prescreenGeneration(subject: $s, payload: $p), policy: $system, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->notes(subject: $s, payload: $p, status: 'in_review')),
            new NamedTransition(name: 'club_vetting.prescreen_hold', from: ['prescreen'], to: 'prescreen_hold', guard: fn (array $s, array $p): bool => app(ClubVettingGuard::class)->prescreenGeneration(subject: $s, payload: $p) && app(ClubVettingGuard::class)->verdict(payload: $p, verdict: 'hold') && is_string($p['case_id'] ?? null) && $p['case_id'] !== '', policy: $system, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->hold(subject: $s, payload: $p)),
            new NamedTransition(name: 'club_vetting.prescreen_reject', from: ['prescreen'], to: 'changes_requested', guard: fn (array $s, array $p): bool => app(ClubVettingGuard::class)->prescreenGeneration(subject: $s, payload: $p) && app(ClubVettingGuard::class)->verdict(payload: $p, verdict: 'reject'), policy: $system, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->notes(subject: $s, payload: $p, status: 'changes_requested')),
            new NamedTransition(name: 'club_vetting.prescreen_resolved_allow', from: ['prescreen_hold'], to: 'in_review', guard: fn (array $s, array $p): bool => $allow($p) && app(ClubVettingGuard::class)->heldCase(subject: $s, payload: $p), policy: $system, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->notes(subject: $s, payload: $p, status: 'in_review')),
            new NamedTransition(name: 'club_vetting.prescreen_resolved_reject', from: ['prescreen_hold'], to: 'changes_requested', guard: fn (array $s, array $p): bool => app(ClubVettingGuard::class)->verdict(payload: $p, verdict: 'reject') && app(ClubVettingGuard::class)->heldCase(subject: $s, payload: $p), policy: $system, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->notes(subject: $s, payload: $p, status: 'changes_requested')),
            new NamedTransition(name: 'club_vetting.request_changes', from: ['in_review'], to: 'changes_requested', guard: fn (): bool => true, policy: $reviewer, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->notes(subject: $s, payload: $p, status: 'changes_requested')),
            new NamedTransition(name: 'club_vetting.resubmit', from: ['changes_requested'], to: 'submitted', guard: fn (): bool => true, policy: $applicant, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->resubmit(subject: $s, payload: $p)),
            new NamedTransition(name: 'club_vetting.approve', from: ['in_review'], to: 'approved', guard: fn (array $s): bool => app(ClubVettingGuard::class)->approval($s), policy: $reviewer, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->resolve(subject: $s, payload: $p, status: 'approved', kind: 'approved')),
            new NamedTransition(name: 'club_vetting.reject', from: ['in_review'], to: 'rejected', guard: fn (): bool => true, policy: $reviewer, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->resolve(subject: $s, payload: $p, status: 'rejected', kind: 'rejected')),
            new NamedTransition(name: 'club_vetting.withdraw', from: ['submitted', 'prescreen', 'prescreen_hold', 'in_review', 'changes_requested'], to: 'withdrawn', guard: fn (): bool => true, policy: $applicant, action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->resolve(subject: $s, payload: $p, status: 'withdrawn', kind: 'withdrawn')),
            new NamedTransition(name: 'club_vetting.revoke', from: ['approved'], to: 'rejected', guard: fn (array $s, array $p): bool => app(ClubVettingGuard::class)->reason($p), policy: fn (?string $a, array $s): bool => app(ClubVettingPolicy::class)->moderator(actorId: $a, subject: $s), action: fn (array $s, array $p) => app(ClubVettingProcessHandler::class)->resolve(subject: $s, payload: $p, status: 'rejected', kind: 'revoked')),
        ];
    }
}
