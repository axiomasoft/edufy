<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\Vetting\VettingProcessHandler;
use Contingent\Domain\Fsm\Guards\VettingGuard;
use Contingent\Domain\Fsm\Policies\VettingPolicy;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedTransition;

final readonly class VettingMachine
{
    public function __construct(private VettingProcessHandler $actions, private VettingGuard $guard, private VettingPolicy $policy) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'vetting.submit', from: '[*]', to: 'submitted', guard: fn (array $payload): bool => isset($payload['school_id'], $payload['user_id']), policy: $this->policy->applicant(...), action: $this->actions->submitAction(...));
    }

    public function fastTrackCreation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'vetting.fast_track_from_existing', from: '[*]', to: 'in_review', guard: $this->guard->canFastTrack(...), policy: $this->policy->applicant(...), action: $this->actions->fastTrackAction(...));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'vetting.start_prescreen', from: ['submitted'], to: 'prescreen', guard: fn (): bool => true, policy: $this->policy->system(...), action: $this->actions->startPrescreenAction(...)),
            new NamedTransition(name: 'vetting.prescreen_allow', from: ['prescreen'], to: 'in_review', guard: $this->guardPrescreenAllow(...), policy: $this->policy->system(...), action: $this->actions->notes(...)),
            new NamedTransition(name: 'vetting.prescreen_hold', from: ['prescreen'], to: 'prescreen_hold', guard: $this->guardPrescreenHold(...), policy: $this->policy->system(...), action: $this->actions->hold(...)),
            new NamedTransition(name: 'vetting.prescreen_reject', from: ['prescreen'], to: 'changes_requested', guard: $this->guardPrescreenReject(...), policy: $this->policy->system(...), action: $this->actions->notes(...)),
            new NamedTransition(name: 'vetting.prescreen_resolved_allow', from: ['prescreen_hold'], to: 'in_review', guard: $this->guardPrescreenResolvedAllow(...), policy: $this->policy->system(...), action: $this->actions->notes(...)),
            new NamedTransition(name: 'vetting.prescreen_resolved_reject', from: ['prescreen_hold'], to: 'changes_requested', guard: $this->guardPrescreenResolvedReject(...), policy: $this->policy->system(...), action: $this->actions->notes(...)),
            new NamedTransition(name: 'vetting.request_changes', from: ['in_review'], to: 'changes_requested', guard: fn (): bool => true, policy: $this->policy->reviewer(...), action: $this->actions->notes(...)),
            new NamedTransition(name: 'vetting.resubmit', from: ['changes_requested'], to: 'submitted', guard: fn (): bool => true, policy: $this->policy->applicant(...), action: $this->actions->resubmit(...)),
            new NamedTransition(name: 'vetting.approve', from: ['in_review'], to: 'approved', guard: fn (): bool => true, policy: $this->policy->reviewer(...), action: $this->actions->approve(...)),
            new NamedTransition(name: 'vetting.reject', from: ['in_review'], to: 'rejected', guard: fn (): bool => true, policy: $this->policy->reviewer(...), action: $this->actions->reject(...)),
            new NamedTransition(name: 'vetting.withdraw', from: ['submitted', 'prescreen', 'prescreen_hold', 'in_review', 'changes_requested'], to: 'withdrawn', guard: fn (): bool => true, policy: $this->policy->applicant(...), action: $this->actions->withdraw(...)),
        ];
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenAllow(array $subject, array $payload): bool
    {
        return $this->guard->hasPrescreenVerdict(payload: $payload, verdict: 'allow');
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenHold(array $subject, array $payload): bool
    {
        return $this->guard->hasPrescreenVerdict(payload: $payload, verdict: 'hold') && $this->guard->hasCaseId($payload);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenReject(array $subject, array $payload): bool
    {
        return $this->guard->hasPrescreenVerdict(payload: $payload, verdict: 'reject');
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenResolvedAllow(array $subject, array $payload): bool
    {
        return $this->guard->hasPrescreenVerdict(payload: $payload, verdict: 'allow') && $this->guard->matchesHeldCase(subject: $subject, payload: $payload);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenResolvedReject(array $subject, array $payload): bool
    {
        return $this->guard->hasPrescreenVerdict(payload: $payload, verdict: 'reject') && $this->guard->matchesHeldCase(subject: $subject, payload: $payload);
    }
}
