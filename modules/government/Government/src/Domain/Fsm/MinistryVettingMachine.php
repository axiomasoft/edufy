<?php

declare(strict_types=1);

namespace Government\Domain\Fsm;

use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedStateCarrier;
use Edufy\Kernel\StateMachine\NamedTransition;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Government\Application\Vetting\MinistryVettingProcessHandler;
use Government\Domain\Fsm\Guards\MinistryVettingGuard;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;

final readonly class MinistryVettingMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'gov_vetting.submit', from: '[*]', to: 'submitted',
            guard: fn (array $p): bool => $this->creationGuard()->creation($p),
            policy: fn (?string $a, array $p): bool => $this->pendingPolicy()->creation(actorId: $a, payload: $p),
            action: fn (array $p, ?string $a): string => $this->process()->submitAction(payload: $p, actorId: $a));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $edges = [];
        $definitions = [
            'start_prescreen' => [['submitted'], 'prescreen', 'system'],
            'prescreen_allow' => [['prescreen'], 'in_review', 'system'],
            'prescreen_hold' => [['prescreen'], 'prescreen_hold', 'system'],
            'prescreen_reject' => [['prescreen'], 'changes_requested', 'system'],
            'prescreen_resolved_allow' => [['prescreen_hold'], 'in_review', 'system'],
            'prescreen_resolved_reject' => [['prescreen_hold'], 'changes_requested', 'system'],
            'request_changes' => [['in_review'], 'changes_requested', 'reviewer'],
            'resubmit' => [['changes_requested'], 'submitted', 'applicant'],
            'approve' => [['in_review'], 'approved', 'reviewer'],
            'reject' => [['in_review'], 'rejected', 'reviewer'],
            'revoke' => [['approved'], 'rejected', 'reviewer'],
            'withdraw' => [['submitted', 'prescreen', 'prescreen_hold', 'in_review', 'changes_requested'], 'withdrawn', 'applicant'],
        ];
        foreach ($definitions as $verb => [$from, $to, $policy]) {
            $edges[] = new NamedTransition(name: 'gov_vetting.'.$verb, from: $from, to: $to,
                guard: fn (array $s, array $p): bool => $this->guard(verb: $verb, subject: $s, payload: $p),
                policy: fn (?string $a, array $s): bool => match ($policy) {
                    'system' => app(MinistryVettingPolicy::class)->system(actorId: $a),
                    'reviewer' => $this->pendingPolicy()->reviewer(actorId: $a, subject: $s),
                    'applicant' => app(MinistryVettingPolicy::class)->applicant(actorId: $a, subject: $s),
                },
                action: fn (array $s, array $p) => $this->process()->transitionAction(verb: $verb, status: $to, subject: $s, payload: $p));
        }

        return $edges;
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    private function guard(string $verb, array $subject, array $payload): bool
    {
        return match ($verb) {
            'approve' => app(MinistryVettingGuard::class)->approval($subject, $payload),
            'resubmit' => app(MinistryVettingGuard::class)->basis($payload),
            'prescreen_allow' => app(MinistryVettingGuard::class)->generation($subject, $payload) && (($payload['verdict'] ?? null) === 'allow' || ($payload['_incomplete'] ?? false) === true),
            'prescreen_hold' => app(MinistryVettingGuard::class)->generation($subject, $payload) && ($payload['verdict'] ?? null) === 'hold' && is_string($payload['case_id'] ?? null) && $payload['case_id'] !== '',
            'prescreen_reject' => app(MinistryVettingGuard::class)->generation($subject, $payload) && ($payload['verdict'] ?? null) === 'reject',
            'prescreen_resolved_allow' => app(MinistryVettingGuard::class)->heldCase($subject, $payload) && ($payload['verdict'] ?? null) === 'allow',
            'prescreen_resolved_reject' => app(MinistryVettingGuard::class)->heldCase($subject, $payload) && ($payload['verdict'] ?? null) === 'reject',
            default => true,
        };
    }

    public function membershipCarrier(): NamedStateCarrier
    {
        return new NamedStateCarrier(fields: ['is_active', 'revoked_at'],
            read: fn (array $s): string => $s['is_active'] ? 'active' : 'closed',
            changes: fn (string $to, array $p): array => ['is_active' => false, 'revoked_at' => $p['_closed_at']]);
    }

    /** @return list<NamedTransition> */
    public function membershipTransitions(): array
    {
        return [
            new NamedTransition(name: 'gov_vetting.expire', from: ['active'], to: 'closed',
                guard: fn (array $s, array $p): bool => $s['expires_at'] < today()->toDateString() && $p['_closed_at'] === $s['expires_at'],
                policy: fn (?string $a): bool => app(MinistryVettingPolicy::class)->system($a),
                action: fn (array $s, array $p) => $this->process()->closeAction(subject: $s, payload: $p, kind: 'expired')),
            new NamedTransition(name: 'gov_vetting.revoke', from: ['active'], to: 'closed',
                guard: fn (array $s, array $p): bool => $p['_closed_at'] === today()->toDateString(),
                policy: fn (?string $a, array $s): bool => $this->pendingPolicy()->reviewer($a, $s),
                action: fn (array $s, array $p) => $this->process()->closeAction(subject: $s, payload: $p, kind: 'revoked')),
        ];
    }

    private function creationGuard(): MinistryVettingGuard
    {
        RuntimeOwnerAdmission::requireFor('government.vetting.execute', null);

        return app(MinistryVettingGuard::class);
    }

    private function pendingPolicy(): MinistryVettingPolicy
    {
        RuntimeOwnerAdmission::requireFor('government.vetting.execute', null);

        return app(MinistryVettingPolicy::class);
    }

    private function process(): MinistryVettingProcessHandler
    {
        RuntimeOwnerAdmission::requireFor('government.vetting.execute', null);

        return app(MinistryVettingProcessHandler::class);
    }
}
