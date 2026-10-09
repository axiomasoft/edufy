<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\Transfer\TransferProcessHandler;
use Contingent\Domain\Fsm\Guards\TransferGuard;
use Contingent\Domain\Fsm\Policies\TransferPolicy;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

/** @phpstan-import-type TransferSubject from \Contingent\Application\Transfer\TransferProcessHandler */
final readonly class TransferMachine
{
    public function __construct(
        private TransferProcessHandler|Closure|null $actions = null,
        private TransferGuard|Closure|null $guards = null,
        private TransferPolicy|Closure|null $policy = null,
    ) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'transfer.initiate', from: '[*]', to: 'draft', guard: fn (...$arguments) => $this->guards()->initiate(...$arguments), policy: fn (...$arguments) => $this->policy()->initiate(...$arguments), action: fn (...$arguments) => $this->actions()->create(...$arguments));
    }

    /** @param TransferSubject $subject */
    private function donorReady(array $subject): bool
    {
        return $subject['to_school_id'] !== null && $this->guards()->donorOpen($subject);
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'transfer.submit', from: ['draft'], to: 'pending_donor', guard: fn (array $s): bool => $s['from_school_id'] !== null, policy: fn (...$arguments) => $this->policy()->submit(...$arguments), action: fn (...$arguments) => $this->actions()->submit(...$arguments)),
            new NamedTransition(name: 'transfer.submit_external_donor', from: ['draft'], to: 'pending_recipient', guard: fn (array $s): bool => $s['from_school_id'] === null && $s['to_school_id'] !== null, policy: fn (...$arguments) => $this->policy()->submit(...$arguments), action: fn (...$arguments) => $this->actions()->submitExternal(...$arguments)),
            new NamedTransition(name: 'transfer.donor_release', from: ['pending_donor'], to: 'pending_recipient', guard: $this->donorReady(...), policy: fn (...$arguments) => $this->policy()->release(...$arguments), action: fn (...$arguments) => $this->actions()->release(...$arguments)),
            new NamedTransition(name: 'transfer.donor_release_outbound', from: ['pending_donor'], to: 'approved', guard: fn (array $s): bool => $s['to_school_id'] === null, policy: fn (...$arguments) => $this->policy()->donor(...$arguments), action: fn (...$arguments) => $this->actions()->release(...$arguments)),
            new NamedTransition(name: 'transfer.accept', from: ['pending_recipient'], to: 'approved', guard: fn (...$arguments) => $this->guards()->accept(...$arguments), policy: fn (...$arguments) => $this->policy()->recipient(...$arguments), action: fn (...$arguments) => $this->actions()->accept(...$arguments)),
            new NamedTransition(name: 'transfer.reject', from: ['pending_recipient'], to: 'cancelled', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->recipient(...$arguments), action: fn (...$arguments) => $this->actions()->reject(...$arguments)),
            new NamedTransition(name: 'transfer.complete', from: ['approved'], to: 'completed', guard: fn (...$arguments) => $this->guards()->complete(...$arguments), policy: fn (...$arguments) => $this->policy()->complete(...$arguments), action: fn (...$arguments) => $this->actions()->complete(...$arguments)),
            new NamedTransition(name: 'transfer.cancel', from: ['draft', 'pending_donor', 'pending_recipient', 'approved'], to: 'cancelled', guard: fn (): bool => true, policy: fn (...$arguments) => $this->policy()->submit(...$arguments), action: fn (...$arguments) => $this->actions()->cancel(...$arguments)),
        ];
    }

    private function actions(): TransferProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.transfer');
        $dependency = $this->actions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TransferProcessHandler::class));
    }

    private function guards(): TransferGuard
    {
        $dependency = $this->guards;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TransferGuard::class));
    }

    private function policy(): TransferPolicy
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.transfer');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(TransferPolicy::class));
    }
}
