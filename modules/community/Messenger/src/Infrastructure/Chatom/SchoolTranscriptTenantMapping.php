<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use AgenTools\Chatom\Contracts\TenantMapping;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use Edufy\Kernel\Tenancy\TenantContext;

/** One injective, current-school mapping. It does not accept aliases or rewrite native source preimages. */
final readonly class SchoolTranscriptTenantMapping implements TenantMapping
{
    public function __construct(private TenantContext $tenant) {}

    public function matches(?string $nativeTenant, ExecutionContext $context): bool
    {
        $scope = $this->tenant->key();

        return $scope->type === 'school' && $scope->id !== null
            && $nativeTenant === 'school:'.$scope->id && $context->session->tenant->value === 'school-'.$scope->id
            && $context->identity->tenant->value === $context->session->tenant->value;
    }
}
