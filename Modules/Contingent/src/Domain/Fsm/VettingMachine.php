<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\Vetting\VettingProcessHandler;
use Contingent\Domain\Fsm\Guards\VettingGuard;
use Contingent\Domain\Fsm\Policies\VettingPolicy;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class VettingMachine
{
    public function __construct(
        private VettingProcessHandler|Closure|null $actions = null,
        private VettingGuard|Closure|null $guard = null,
        private VettingPolicy|Closure|null $policy = null,
    ) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'vetting.submit', from: '[*]', to: 'submitted', guard: fn (array $payload): bool => isset($payload['school_id'], $payload['user_id']), policy: fn (...$arguments) => $this->policy()->applicant(...$arguments), action: fn (...$arguments) => $this->actions()->submitAction(...$arguments));
    }

    public function fastTrackCreation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'vetting.fast_track_from_existing', from: '[*]', to: 'in_review', guard: fn (...$arguments) => $this->guard()->canFastTrack(...$arguments), policy: fn (...$arguments) => $this->policy()->applicant(...$arguments), action: fn (...$arguments) => $this->actions()->fastTrackAction(...$arguments));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'vetting.start_prescreen', from: ['submitted'], to: 'prescreen', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->system(...$arguments), action: fn (...$arguments) => $this->actions()->startPrescreenAction(...$arguments)),
            new NamedTransition(name: 'vetting.prescreen_allow', from: ['prescreen'], to: 'in_review', guard: $this->guardPrescreenAllow(...), policy: fn (...$arguments) => $this->policy()->system(...$arguments), action: fn (...$arguments) => $this->actions()->notes(...$arguments)),
            new NamedTransition(name: 'vetting.prescreen_hold', from: ['prescreen'], to: 'prescreen_hold', guard: $this->guardPrescreenHold(...), policy: fn (...$arguments) => $this->policy()->system(...$arguments), action: fn (...$arguments) => $this->actions()->hold(...$arguments)),
            new NamedTransition(name: 'vetting.prescreen_reject', from: ['prescreen'], to: 'changes_requested', guard: $this->guardPrescreenReject(...), policy: fn (...$arguments) => $this->policy()->system(...$arguments), action: fn (...$arguments) => $this->actions()->notes(...$arguments)),
            new NamedTransition(name: 'vetting.prescreen_resolved_allow', from: ['prescreen_hold'], to: 'in_review', guard: $this->guardPrescreenResolvedAllow(...), policy: fn (...$arguments) => $this->policy()->system(...$arguments), action: fn (...$arguments) => $this->actions()->notes(...$arguments)),
            new NamedTransition(name: 'vetting.prescreen_resolved_reject', from: ['prescreen_hold'], to: 'changes_requested', guard: $this->guardPrescreenResolvedReject(...), policy: fn (...$arguments) => $this->policy()->system(...$arguments), action: fn (...$arguments) => $this->actions()->notes(...$arguments)),
            new NamedTransition(name: 'vetting.request_changes', from: ['in_review'], to: 'changes_requested', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->reviewer(...$arguments), action: fn (...$arguments) => $this->actions()->notes(...$arguments)),
            new NamedTransition(name: 'vetting.resubmit', from: ['changes_requested'], to: 'submitted', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->applicant(...$arguments), action: fn (...$arguments) => $this->actions()->resubmit(...$arguments)),
            new NamedTransition(name: 'vetting.approve', from: ['in_review'], to: 'approved', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->reviewer(...$arguments), action: fn (...$arguments) => $this->actions()->approve(...$arguments)),
            new NamedTransition(name: 'vetting.reject', from: ['in_review'], to: 'rejected', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->reviewer(...$arguments), action: fn (...$arguments) => $this->actions()->reject(...$arguments)),
            new NamedTransition(name: 'vetting.withdraw', from: ['submitted', 'prescreen', 'prescreen_hold', 'in_review', 'changes_requested'], to: 'withdrawn', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->applicant(...$arguments), action: fn (...$arguments) => $this->actions()->withdraw(...$arguments)),
        ];
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenAllow(array $subject, array $payload): bool
    {
        return $this->guard()->hasPrescreenVerdict(payload: $payload, verdict: 'allow');
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenHold(array $subject, array $payload): bool
    {
        return $this->guard()->hasPrescreenVerdict(payload: $payload, verdict: 'hold') && $this->guard()->hasCaseId($payload);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenReject(array $subject, array $payload): bool
    {
        return $this->guard()->hasPrescreenVerdict(payload: $payload, verdict: 'reject');
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenResolvedAllow(array $subject, array $payload): bool
    {
        return $this->guard()->hasPrescreenVerdict(payload: $payload, verdict: 'allow') && $this->guard()->matchesHeldCase(subject: $subject, payload: $payload);
    }

    /**
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>  $payload
     */
    private function guardPrescreenResolvedReject(array $subject, array $payload): bool
    {
        return $this->guard()->hasPrescreenVerdict(payload: $payload, verdict: 'reject') && $this->guard()->matchesHeldCase(subject: $subject, payload: $payload);
    }

    private function actions(): VettingProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.vetting');
        $dependency = $this->actions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(VettingProcessHandler::class));
    }

    private function guard(): VettingGuard
    {
        $dependency = $this->guard;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(VettingGuard::class));
    }

    private function policy(): VettingPolicy
    {
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(VettingPolicy::class));
    }
}
