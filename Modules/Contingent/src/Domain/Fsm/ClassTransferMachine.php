<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\ClassTransfer\ClassTransferProcessHandler;
use Contingent\Domain\Fsm\Policies\CanManageSchoolTransition;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class ClassTransferMachine
{
    public function __construct(
        private ClassTransferProcessHandler|Closure|null $handler = null,
        private CanManageSchoolTransition|Closure|null $policy = null,
    ) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'class_transfer.request', from: 'enrolled', to: 'requested', guard: fn (array $payload): bool => isset($payload['from_class_enrollment_id'], $payload['to_class_id']), policy: fn (...$arguments) => $this->policy()->request(...$arguments), action: fn (...$arguments) => $this->handler()->create(...$arguments));
    }

    public function assignment(): NamedCreationTransition
    {
        return new NamedCreationTransition(
            name: 'class_transfer.assign',
            from: 'unassigned',
            to: 'reassigned',
            guard: fn (...$arguments) => $this->handler()->canAssign(...$arguments),
            policy: fn (...$arguments) => $this->policy()->request(...$arguments),
            action: fn (...$arguments) => $this->handler()->createAssignment(...$arguments),
        );
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $noop = fn (array $snapshot, array $payload): null => null;

        return [
            new NamedTransition(name: 'class_transfer.approve', from: ['requested'], to: 'approved', guard: $this->guardCanApprove(...), policy: fn (...$arguments) => $this->policy()->staff(...$arguments), action: $noop),
            new NamedTransition(name: 'class_transfer.execute', from: ['approved'], to: 'reassigned', guard: $this->guardCanExecute(...), policy: fn (...$arguments) => $this->policy()->staff(...$arguments), action: fn (...$arguments) => $this->handler()->execute(...$arguments)),
            new NamedTransition(name: 'class_transfer.cancel', from: ['requested', 'approved'], to: 'cancelled', guard: fn (array $snapshot, array $payload): bool => true, policy: fn (...$arguments) => $this->policy()->cancel(...$arguments), action: $noop),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function guardCanApprove(array $snapshot, array $payload): bool
    {
        return $this->handler()->canApprove(snapshot: $snapshot);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function guardCanExecute(array $snapshot, array $payload): bool
    {
        return $this->handler()->canExecute(snapshot: $snapshot);
    }

    private function handler(): ClassTransferProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.class_transfer');
        $dependency = $this->handler;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(ClassTransferProcessHandler::class));
    }

    private function policy(): CanManageSchoolTransition
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.class_transfer');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(CanManageSchoolTransition::class));
    }
}
