<?php

declare(strict_types=1);

namespace Social\Infrastructure\Clients\Identity;

use Edufy\Runtime\CapabilityUnavailable;
use Social\Application\Ports\Identity\ConsentRecord;

/** identity.consent.read for one student and type; records are checked against the request (fail closed on mismatch). */
final readonly class IdentityConsents
{
    public function __construct(private IdentityPrincipals $identity) {}

    /** @return array{current: ?ConsentRecord, revocations: list<ConsentRecord>} */
    public function read(string $studentId, string $type, ?string $schoolId, string $purpose): array
    {
        $data = $this->identity->call('identity.consent.read', [
            'student_id' => $studentId, 'types' => [$type], 'school_id' => $schoolId, 'scope' => null, 'revocations_since' => null,
        ], $purpose, $schoolId);
        $row = $data['consents'][0] ?? null;
        if (! is_array($row) || ($row['type'] ?? null) !== $type || ! array_key_exists('current', $row) || ! is_array($data['revocations'] ?? null)) {
            throw $this->mismatch($purpose);
        }

        return [
            'current' => $row['current'] === null ? null : $this->record($row['current'], $studentId, $type, $purpose),
            'revocations' => array_map(fn (mixed $r): ConsentRecord => $this->record($r, $studentId, $type, $purpose), array_values($data['revocations'])),
        ];
    }

    private function record(mixed $c, string $studentId, string $type, string $purpose): ConsentRecord
    {
        if (! is_array($c) || ($c['student_id'] ?? null) !== $studentId || ($c['type'] ?? null) !== $type) {
            throw $this->mismatch($purpose);
        }

        return new ConsentRecord($c['id'], $c['actor_id'], $c['student_id'], $c['type'], $c['school_id'], $c['policy_version'], $c['granted'], $c['granted_at']);
    }

    private function mismatch(string $purpose): CapabilityUnavailable
    {
        return new CapabilityUnavailable('community.identity.'.$purpose, 'identity', 'wire:consent_reference_mismatch');
    }
}
