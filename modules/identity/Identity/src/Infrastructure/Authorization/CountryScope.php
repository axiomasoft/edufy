<?php

declare(strict_types=1);

namespace Identity\Infrastructure\Authorization;

use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\ResolvedAssignmentScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\TenantRef;
use Illuminate\Support\Str;

/** An external country reference. School resolves its active territory through Government before asking Identity for the grant. */
final class CountryScope implements AssignmentScopeDefinition
{
    public function type(): string
    {
        return 'country';
    }

    public function model(): ?string
    {
        return null;
    }

    public function resolve(AssignmentScopeRef $ref): ?ResolvedAssignmentScope
    {
        return $ref->type() === $this->type() && Str::isUuid($ref->id())
            ? new ResolvedAssignmentScope($ref, TenantRef::global())
            : null;
    }
}
