<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Permissions;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Vaulter\Drive\Access\ValueObjects\AccessScope;
use Vaulter\Drive\Access\ValueObjects\Decision;
use Vaulter\Drive\Access\ValueObjects\Subject;
use Vaulter\Drive\Contracts\Access\PermissionDriver;
use Vaulter\Drive\Enums\Access\Effect;

final class BillingDocumentPermissionDriver implements PermissionDriver
{
    public function resolve(Subject $subject, Authorizable $actor, AccessScope $scope): ?Decision
    {
        return null;
    }

    public function override(Authorizable $actor, AccessScope $scope): ?Effect
    {
        return $scope->profile === 'billing-legal-docs' && $this->subjectsFor($actor) !== [] ? null : Effect::Deny;
    }

    public function subjectsFor(Authorizable $actor): array
    {
        $id = $actor instanceof Authenticatable ? $actor->getAuthIdentifier() : null;

        return is_string($id) && $id !== '' ? [Subject::make('user', $id)] : [];
    }

    public function canCreateIn(Authorizable $actor, AccessScope $scope): bool
    {
        return $this->override($actor, $scope) === null;
    }
}
