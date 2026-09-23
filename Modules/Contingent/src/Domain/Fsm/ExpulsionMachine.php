<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\Expulsion\ExpulsionProcessHandler;
use Contingent\Domain\Fsm\Policies\CanManageSchoolTransition;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedTransition;

final readonly class ExpulsionMachine
{
    public function __construct(private ExpulsionProcessHandler $handler, private CanManageSchoolTransition $policy) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'expulsion.request', from: 'active', to: 'requested', guard: fn (array $payload): bool => isset($payload['enrollment_id'], $payload['student_id'], $payload['basis_hint']), policy: $this->policy->request(...), action: $this->handler->create(...));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $noop = fn (array $snapshot, array $payload): null => null;

        return [
            new NamedTransition(name: 'expulsion.take_in_review', from: ['requested'], to: 'in_review', guard: fn (array $snapshot, array $payload): bool => true, policy: $this->policy->staff(...), action: $noop),
            new NamedTransition(name: 'expulsion.approve', from: ['in_review'], to: 'approved', guard: fn (array $snapshot, array $payload): bool => true, policy: $this->policy->staff(...), action: $this->handler->approve(...)),
            new NamedTransition(name: 'expulsion.finalize', from: ['approved'], to: 'expelled', guard: $this->guardCanFinalize(...), policy: $this->policy->staff(...), action: $this->handler->finalize(...)),
            new NamedTransition(name: 'expulsion.cancel', from: ['requested', 'in_review', 'approved'], to: 'cancelled', guard: fn (array $snapshot, array $payload): bool => true, policy: $this->policy->cancel(...), action: $noop),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function guardCanFinalize(array $snapshot, array $payload): bool
    {
        return $this->handler->canFinalize(snapshot: $snapshot);
    }
}
