<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Clients\Identity;

use Illuminate\Auth\Access\AuthorizationException;
use SchoolOrg\Application\Ports\Identity\SchoolCreationAuthorizer;

/** School creation right over identity.global_grants.evaluate (school.create in the country); deny is an answer, an unclear one fails closed. */
final readonly class HttpSchoolCreationAuthorizer implements SchoolCreationAuthorizer
{
    public function __construct(private IdentityPrincipals $principals) {}

    public function assertAllowed(string $actorId, string $countryId): void
    {
        $decision = $this->principals->call('identity.global_grants.evaluate',
            ['actor_id' => $actorId, 'permission' => 'school.create', 'panel_id' => null, 'context' => ['country_id' => $countryId, 'platform_only' => true]],
            'school_creation_authorizer.assert_allowed');
        if (($decision['allowed'] ?? null) !== true) {
            throw new AuthorizationException('The actor cannot create a school.');
        }
    }
}
