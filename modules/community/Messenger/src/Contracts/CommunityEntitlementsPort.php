<?php

declare(strict_types=1);

namespace Messenger\Contracts;

interface CommunityEntitlementsPort
{
    /**
     * The beneficiary is a typed Commerce reference, such as school:<uuid>.
     *
     * @return array<string, CommunityEntitlementDecision> Decisions keyed by Commerce feature.
     */
    public function checkMany(string $tenantId, string $actorId, string $beneficiary, string $surfaceKind, string $serviceContext): array;
}
