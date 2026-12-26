<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Gating;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Vaulter\Documents\Contracts\CollaborationProtocolDriver;
use Vaulter\Documents\Data\Collaboration\CollaborationGrant;
use Vaulter\Documents\Data\Collaboration\CollaborationMode;
use Vaulter\Documents\Data\Collaboration\CollaborationSession;

final readonly class TariffGatedCollaborationProtocolDriver implements CollaborationProtocolDriver
{
    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(
        private CollaborationProtocolDriver $inner,
        private TenantFeatureEntitlementPort $entitlements,
        private string $featureKey,
        private string $serviceContext = 'school_lesson',
    ) {}

    public static function normalizeActorRef(int|string|null $rawPrincipalId): string
    {
        if (! is_string($rawPrincipalId)) {
            throw new InvalidArgumentException('Collaboration principal id must be a UUID string.');
        }

        $trimmed = strtolower(trim($rawPrincipalId));
        $uuid = str_starts_with($trimmed, 'user:') ? substr($trimmed, 5) : $trimmed;
        if (preg_match(self::UUID_PATTERN, $uuid) !== 1) {
            throw new InvalidArgumentException('Collaboration principal id is not a valid UUID: '.$rawPrincipalId);
        }

        return 'user:'.$uuid;
    }

    public function protocol(): string
    {
        return $this->inner->protocol();
    }

    public function version(): string
    {
        return $this->inner->version();
    }

    public function supportsState(
        string $documentType,
        string $stateFormat,
        int $schemaVersion,
        bool $hasCheckpoint,
        CollaborationMode $mode,
    ): bool {
        return $this->inner->supportsState($documentType, $stateFormat, $schemaVersion, $hasCheckpoint, $mode);
    }

    public function issueSession(CollaborationGrant $grant): CollaborationSession
    {
        if ($grant->tenant === null || $grant->tenant === '') {
            throw new RuntimeException('Collaboration session requires an active tenant UUID.');
        }

        if ($grant->notAfter > time() + 300) {
            throw new RuntimeException('Collaboration grant TTL exceeds 300 seconds.');
        }

        $canonicalActorRef = self::normalizeActorRef($grant->principal->id);

        $decision = $this->entitlements->checkMany(
            tenantId: (string) $grant->tenant,
            actorRef: $canonicalActorRef,
            featureKeys: [$this->featureKey],
            serviceContexts: [$this->serviceContext],
            purpose: 'vaulter_collab.entitlement_check',
        )[$this->featureKey];

        if (! $decision['allowed']) {
            throw new AccessDeniedHttpException('Tenant is not entitled to '.$this->featureKey.'.');
        }

        $session = $this->inner->issueSession($grant);
        if ($session->protocol === 'yjs') {
            RoomTenantMiddleware::remember((string) $grant->tenant, $grant->nodeId);
        }

        return $session;
    }
}
