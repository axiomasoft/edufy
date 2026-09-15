<?php

declare(strict_types=1);

namespace Contingent\Domain\Fsm;

use Contingent\Application\EducationForm\EducationFormProcessHandler;
use Contingent\Domain\Fsm\Guards\FormGuard;
use Contingent\Domain\Fsm\Policies\FormPolicy;
use Platform\Contracts\NamedCreationTransition;
use Platform\Contracts\NamedTransition;

final readonly class AttestationMachine
{
    public function __construct(
        private EducationFormProcessHandler $actions,
        private FormGuard $guard,
        private FormPolicy $policy,
    ) {}

    public function creation(): NamedCreationTransition
    {
        return new NamedCreationTransition(name: 'form.attestation_open', from: '[*]', to: 'attestation_active', guard: $this->guard->canOpenAttestation(...), policy: $this->policy->manage(...), action: $this->actions->openAttestation(...));
    }

    /** @return list<NamedTransition> */
    public function transitions(): array
    {
        return [
            new NamedTransition(name: 'form.attestation_close', from: ['attestation_active'], to: 'attestation_closed', guard: $this->guard->canCloseAttestation(...), policy: $this->policy->manage(...), action: $this->actions->closeAttestation(...)),
        ];
    }
}
