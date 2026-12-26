<?php

declare(strict_types=1);

namespace Government\Infrastructure\Authorization;

use AzGuard\Contracts\Scopes\AssignmentScopeDefinition;
use AzGuard\Contracts\Scopes\ResolvedAssignmentScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\TenantRef;
use Government\Domain\Models\Ministry;
use Illuminate\Support\Str;

/** Local ministry assignment scope backed by Government's Ministry table. */
final class MinistryScope implements AssignmentScopeDefinition
{
    public function type(): string
    {
        return 'ministry';
    }

    public function model(): ?string
    {
        return Ministry::class;
    }

    public function resolve(AssignmentScopeRef $ref): ?ResolvedAssignmentScope
    {
        if ($ref->type() !== $this->type() || ! Str::isUuid($ref->id())) {
            return null;
        }
        $ministry = Ministry::query()->find($ref->id());

        return $ministry instanceof Ministry
            ? new ResolvedAssignmentScope($ref, TenantRef::global(), $ministry)
            : null;
    }
}
