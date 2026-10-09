<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\Expulsion\ExpulsionProcessHandler;
use Contingent\Domain\Fsm\Policies\CanManageSchoolTransition;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class ExpulsionMachine
{
    public function __construct(
        private ExpulsionProcessHandler|Closure|null $handler = null,
        private CanManageSchoolTransition|Closure|null $policy = null,
    ) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'expulsion.request', from: 'active', to: 'requested', guard: fn (array $payload): bool => isset($payload['enrollment_id'], $payload['student_id'], $payload['basis_hint']), policy: fn (...$arguments) => $this->policy()->request(...$arguments), action: fn (...$arguments) => $this->handler()->create(...$arguments));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        $noop = fn (array $snapshot, array $payload): null => null;

        return [
            new NamedTransition(name: 'expulsion.take_in_review', from: ['requested'], to: 'in_review', guard: fn (array $snapshot, array $payload): bool => true, policy: fn (...$arguments) => $this->policy()->staff(...$arguments), action: $noop),
            new NamedTransition(name: 'expulsion.approve', from: ['in_review'], to: 'approved', guard: fn (array $snapshot, array $payload): bool => true, policy: fn (...$arguments) => $this->policy()->staff(...$arguments), action: fn (...$arguments) => $this->handler()->approve(...$arguments)),
            new NamedTransition(name: 'expulsion.finalize', from: ['approved'], to: 'expelled', guard: $this->guardCanFinalize(...), policy: fn (...$arguments) => $this->policy()->staff(...$arguments), action: fn (...$arguments) => $this->handler()->finalize(...$arguments)),
            new NamedTransition(name: 'expulsion.cancel', from: ['requested', 'in_review', 'approved'], to: 'cancelled', guard: fn (array $snapshot, array $payload): bool => true, policy: fn (...$arguments) => $this->policy()->cancel(...$arguments), action: $noop),
        ];
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $payload
     */
    private function guardCanFinalize(array $snapshot, array $payload): bool
    {
        return $this->handler()->canFinalize(snapshot: $snapshot);
    }

    private function handler(): ExpulsionProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.expulsion');
        $dependency = $this->handler;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(ExpulsionProcessHandler::class));
    }

    private function policy(): CanManageSchoolTransition
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.expulsion');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(CanManageSchoolTransition::class));
    }
}
