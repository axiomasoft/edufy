<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Closure;
use App\Runtime\CompositionManifest;

use Contingent\Application\EducationForm\EducationFormProcessHandler;
use Contingent\Domain\Fsm\Guards\FormGuard;
use Contingent\Domain\Fsm\Policies\FormPolicy;
use Edufy\Kernel\StateMachine\NamedCreationTransition;
use Edufy\Kernel\StateMachine\NamedTransition;

final readonly class AttestationMachine
{
    public function __construct(
        private EducationFormProcessHandler|Closure|null $actions = null,
        private FormGuard|Closure|null $guard = null,
        private FormPolicy|Closure|null $policy = null,
    ) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'form.attestation_open', from: '[*]', to: 'attestation_active', guard: fn (...$arguments) => $this->guard()->canOpenAttestation(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->openAttestation(...$arguments));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'form.attestation_close', from: ['attestation_active'], to: 'attestation_closed', guard: fn (...$arguments) => $this->guard()->canCloseAttestation(...$arguments), policy: fn (...$arguments) => $this->policy()->manage(...$arguments), action: fn (...$arguments) => $this->actions()->closeAttestation(...$arguments)),
        ];
    }

    private function actions(): EducationFormProcessHandler
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.attestation');
        $dependency = $this->actions;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(EducationFormProcessHandler::class));
    }

    private function guard(): FormGuard
    {
        $dependency = $this->guard;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(FormGuard::class));
    }

    private function policy(): FormPolicy
    {
        app(CompositionManifest::class)->requireCapability('school.contingent.attestation');
        $dependency = $this->policy;

        return $dependency instanceof Closure ? $dependency() : ($dependency ?? app(FormPolicy::class));
    }
}
