<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz;

use Commerz\Panels\Contracts\PanelPermissions;
use Edufy\Runtime\Auth\PrincipalResolver;
use Marketplace\Application\Ports\Identity\AccountReader;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelReference;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

final readonly class EdufyPanelPermissions implements PanelPermissions
{
    public function __construct(
        private TenantRuntime $runtime,
        private PrincipalResolver $principals,
        private AccountReader $accounts,
    ) {}

    public function allows(PanelContext $context, PanelReference $panel, string $action): bool
    {
        // Commerz package panels read across channels. School operations enter through SchoolChannelIsolationGuard.
        if ($this->runtime->current()->kind !== ContextKind::Central || $context->tenant->id() !== 'platform'
            || $context->actorKind !== 'user' || $context->actorId === null) {
            return false;
        }
        $principal = $this->principals->resolve();

        return $principal !== null && $principal->getAuthIdentifier() === $context->actorId
            && $this->accounts->isPlatformAdministrator($context->actorId);
    }
}
