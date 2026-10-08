<?php

declare(strict_types=1);

namespace Government\Domain\Fsm;

use Government\Application\Vetting\MinistryVettingProcessHandler;
use Government\Domain\Fsm\Guards\MinistryVettingGuard;
use Government\Domain\Fsm\Policies\MinistryVettingPolicy;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedStateCarrier;
use Platform\Contracts\NamedTransition;

final readonly class MinistryVettingMachine
{
    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'gov_vetting.submit', from: '[*]', to: 'submitted',
            guard: fn (array $p): bool => app(MinistryVettingGuard::class)->creation($p),
            policy: fn (?string $a, array $p): bool => app(MinistryVettingPolicy::class)->creation(actorId: $a, payload: $p),
            action: fn (array $p, ?string $a): string => app(MinistryVettingProcessHandler::class)->submitAction(payload: $p, actorId: $a));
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
                    'reviewer' => app(MinistryVettingPolicy::class)->reviewer(actorId: $a, subject: $s),
                    'applicant' => app(MinistryVettingPolicy::class)->applicant(actorId: $a, subject: $s),
                },
                action: fn (array $s, array $p) => app(MinistryVettingProcessHandler::class)->transitionAction(verb: $verb, status: $to, subject: $s, payload: $p));
        }

        return $edges;
    }

    /**
     * @param  array<array-key, mixed>  $subject
     * @param  array<array-key, mixed>  $payload
     */
    private function guard(string $verb, array $subject, array $payload): bool
    {
        $guard = app(MinistryVettingGuard::class);

        return match ($verb) {
            'approve' => $guard->approval($subject, $payload),
            'resubmit' => $guard->basis($payload),
            'prescreen_allow' => $guard->generation($subject, $payload) && (($payload['verdict'] ?? null) === 'allow' || ($payload['_incomplete'] ?? false) === true),
            'prescreen_hold' => $guard->generation($subject, $payload) && ($payload['verdict'] ?? null) === 'hold' && is_string($payload['case_id'] ?? null) && $payload['case_id'] !== '',
            'prescreen_reject' => $guard->generation($subject, $payload) && ($payload['verdict'] ?? null) === 'reject',
            'prescreen_resolved_allow' => $guard->heldCase($subject, $payload) && ($payload['verdict'] ?? null) === 'allow',
            'prescreen_resolved_reject' => $guard->heldCase($subject, $payload) && ($payload['verdict'] ?? null) === 'reject',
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
                action: fn (array $s, array $p) => app(MinistryVettingProcessHandler::class)->closeAction(subject: $s, payload: $p, kind: 'expired')),
            new NamedTransition(name: 'gov_vetting.revoke', from: ['active'], to: 'closed',
                guard: fn (array $s, array $p): bool => $p['_closed_at'] === today()->toDateString(),
                policy: fn (?string $a, array $s): bool => app(MinistryVettingPolicy::class)->reviewer($a, $s),
                action: fn (array $s, array $p) => app(MinistryVettingProcessHandler::class)->closeAction(subject: $s, payload: $p, kind: 'revoked')),
        ];
    }
}
