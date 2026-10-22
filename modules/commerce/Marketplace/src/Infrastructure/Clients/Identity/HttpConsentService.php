<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Clients\Identity;

use Edufy\Runtime\CapabilityUnavailable;
use Marketplace\Application\Ports\Identity\ConsentRecord;
use Marketplace\Application\Ports\Identity\ConsentService;

/** Scoped consent read over identity.consent.read (Marketplace only reads; writes stay with identity callers). */
final readonly class HttpConsentService implements ConsentService
{
    public function __construct(private IdentityPrincipals $identity) {}

    public function currentScoped(string $studentId, string $type, string $scopeType, string $scopeId): ?ConsentRecord
    {
        $data = $this->identity->call('identity.consent.read', [
            'student_id' => $studentId, 'types' => [$type], 'school_id' => null,
            'scope' => ['type' => $scopeType, 'id' => $scopeId], 'revocations_since' => null,
        ], 'consent_service.current_scoped');
        $row = $data['consents'][0] ?? null;
        if (! is_array($row) || ($row['type'] ?? null) !== $type || ! array_key_exists('current', $row)) {
            throw new CapabilityUnavailable('commerce.identity.consent_service.current_scoped', 'identity', 'wire:consent_reference_mismatch');
        }
        $c = $row['current'];
        if ($c === null) {
            return null;
        }
        if (! is_array($c) || $c['student_id'] !== $studentId || $c['type'] !== $type) {
            throw new CapabilityUnavailable('commerce.identity.consent_service.current_scoped', 'identity', 'wire:consent_reference_mismatch');
        }

        return new ConsentRecord($c['id'], $c['actor_id'], $c['student_id'], $c['type'], $c['school_id'], $c['policy_version'], $c['granted'], $c['granted_at']);
    }
}
