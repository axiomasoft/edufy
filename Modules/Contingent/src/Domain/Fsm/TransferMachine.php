<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\Transfer\TransferProcessHandler;
use Contingent\Domain\Fsm\Guards\TransferGuard;
use Contingent\Domain\Fsm\Policies\TransferPolicy;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedTransition;

/** @phpstan-import-type TransferSubject from \Contingent\Application\Transfer\TransferProcessHandler */
final readonly class TransferMachine
{
    public function __construct(private TransferProcessHandler $actions, private TransferGuard $guards, private TransferPolicy $policy) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'transfer.initiate', from: '[*]', to: 'draft', guard: $this->guards->initiate(...), policy: $this->policy->initiate(...), action: $this->actions->create(...));
    }

    /** @param TransferSubject $subject */
    private function donorReady(array $subject): bool
    {
        return $subject['to_school_id'] !== null && $this->guards->donorOpen($subject);
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'transfer.submit', from: ['draft'], to: 'pending_donor', guard: fn (array $s): bool => $s['from_school_id'] !== null, policy: $this->policy->submit(...), action: $this->actions->submit(...)),
            new NamedTransition(name: 'transfer.submit_external_donor', from: ['draft'], to: 'pending_recipient', guard: fn (array $s): bool => $s['from_school_id'] === null && $s['to_school_id'] !== null, policy: $this->policy->submit(...), action: $this->actions->submitExternal(...)),
            new NamedTransition(name: 'transfer.donor_release', from: ['pending_donor'], to: 'pending_recipient', guard: $this->donorReady(...), policy: $this->policy->release(...), action: $this->actions->release(...)),
            new NamedTransition(name: 'transfer.donor_release_outbound', from: ['pending_donor'], to: 'approved', guard: fn (array $s): bool => $s['to_school_id'] === null, policy: $this->policy->donor(...), action: $this->actions->release(...)),
            new NamedTransition(name: 'transfer.accept', from: ['pending_recipient'], to: 'approved', guard: $this->guards->accept(...), policy: $this->policy->recipient(...), action: $this->actions->accept(...)),
            new NamedTransition(name: 'transfer.reject', from: ['pending_recipient'], to: 'cancelled', guard: fn (): bool => true, policy: $this->policy->recipient(...), action: $this->actions->reject(...)),
            new NamedTransition(name: 'transfer.complete', from: ['approved'], to: 'completed', guard: $this->guards->complete(...), policy: $this->policy->complete(...), action: $this->actions->complete(...)),
            new NamedTransition(name: 'transfer.cancel', from: ['draft', 'pending_donor', 'pending_recipient', 'approved'], to: 'cancelled', guard: fn (): bool => true, policy: $this->policy->submit(...), action: $this->actions->cancel(...)),
        ];
    }
}
