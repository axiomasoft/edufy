<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler;

use Billing\Contracts\SchoolPortalEntitlementPort;
use Closure;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\WireException;
use Illuminate\Support\Str;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;

final readonly class TarifflerSchoolPortalEntitlement implements SchoolPortalEntitlementPort
{
    /** @param Closure(string): WireClient $ownerClient */
    public function __construct(
        private Closure $ownerClient,
        private DecideAccess $access,
    ) {}

    public function allowsSchoolPortal(string $schoolId): bool
    {
        $credential = request()->header('X-Actor-Credential');
        if (! is_string($credential) || $credential === '') {
            return false;
        }

        try {
            $id = CallContext::uuid();
            $principal = (new PrincipalClient(($this->ownerClient)('identity')))->validate('commerce', new CallContext(
                $id, $id, ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principals.validate'],
                actorCredential: $credential,
            ));
            $actor = $principal->facts['account_id'] ?? null;
            if ($principal->denied() || ! is_string($actor) || ! Str::isUuid($actor)) {
                return false;
            }

            return $this->allows($schoolId, new Ref('edufy', 'user', $actor));
        } catch (WireException) {
            return false;
        }
    }

    public function allowsPublicSchoolPortal(string $schoolId): bool
    {
        return $this->allows($schoolId, new Ref('edufy', 'service', 'public'));
    }

    private function allows(string $schoolId, Ref $actor): bool
    {
        return $this->access->decide(new AccessQuery(
            new Ref('edufy', 'space', config('tariffler.space_id')),
            $actor,
            new Ref('edufy', 'school', $schoolId),
            'platform.school_portal',
            'school_lesson',
        ))->outcome === DecisionOutcome::Allow;
    }
}
