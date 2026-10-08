<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\ClassTransfer\ClassTransferProcessHandler;
use Contingent\Domain\Fsm\Policies\CanManageSchoolTransition;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedTransition;

final readonly class ClassTransferMachine
{
    public function __construct(private ClassTransferProcessHandler $handler, private CanManageSchoolTransition $policy) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'class_transfer.request', from: 'enrolled', to: 'requested', guard: fn (array $payload): bool => isset($payload['from_class_enrollment_id'], $payload['to_class_id']), policy: $this->policy->request(...), action: $this->handler->create(...));
    }

    public function assignment(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'class_transfer.assign',
            from: 'unassigned',
            to: 'reassigned',
            guard: $this->handler->canAssign(...),
            policy: $this->policy->request(...),
            action: $this->handler->createAssignment(...),
        );
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $noop = fn (array $snapshot, array $payload): null => null;

        return [
            new NamedTransition(name: 'class_transfer.approve', from: ['requested'], to: 'approved', guard: $this->guardCanApprove(...), policy: $this->policy->staff(...), action: $noop),
            new NamedTransition(name: 'class_transfer.execute', from: ['approved'], to: 'reassigned', guard: $this->guardCanExecute(...), policy: $this->policy->staff(...), action: $this->handler->execute(...)),
            new NamedTransition(name: 'class_transfer.cancel', from: ['requested', 'approved'], to: 'cancelled', guard: fn (array $snapshot, array $payload): bool => true, policy: $this->policy->cancel(...), action: $noop),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function guardCanApprove(array $snapshot, array $payload): bool
    {
        return $this->handler->canApprove(snapshot: $snapshot);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function guardCanExecute(array $snapshot, array $payload): bool
    {
        return $this->handler->canExecute(snapshot: $snapshot);
    }
}
