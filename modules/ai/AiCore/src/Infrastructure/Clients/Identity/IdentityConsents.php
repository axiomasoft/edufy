<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\ConsentRecord;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** identity.consent.read for one student and type in the school (or platform) envelope; records must match the request. */
final readonly class IdentityConsents
{
    public function __construct(private WireClient $client) {}

    /** @return array{current: ?ConsentRecord, revocations: list<ConsentRecord>} */
    public function read(string $studentId, string $type, ?string $schoolId, string $purpose): array
    {
        $result = $this->client->call('identity.consent.read',
            ['student_id' => $studentId, 'types' => [$type], 'school_id' => $schoolId, 'scope' => null, 'revocations_since' => null],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $schoolId, 'purpose' => 'consent.read']));
        $data = $result->data['result'] ?? null;
        $row = is_array($data) ? ($data['consents'][0] ?? null) : null;
        if (! $result->ok() || $result->pending() || ! is_array($row) || ($row['type'] ?? null) !== $type
            || ! array_key_exists('current', $row) || ! is_array($data['revocations'] ?? null)) {
            throw $this->unavailable($purpose, $result->error->value ?? 'contract_violation');
        }
        $revocations = [];
        foreach ($data['revocations'] as $revocation) {
            $record = $this->record($revocation, $studentId, $type, $schoolId, $purpose);
            if ($record->granted) {
                throw $this->unavailable($purpose, 'history_reference_mismatch');
            }
            $revocations[] = $record;
        }

        return ['current' => $row['current'] === null ? null : $this->record($row['current'], $studentId, $type, $schoolId, $purpose), 'revocations' => $revocations];
    }

    private function record(mixed $value, string $student, string $type, ?string $school, string $purpose): ConsentRecord
    {
        if (! is_array($value) || ($value['student_id'] ?? null) !== $student || ($value['type'] ?? null) !== $type
            || ! array_key_exists('school_id', $value) || $value['school_id'] !== $school || ! is_bool($value['granted'] ?? null)) {
            throw $this->unavailable($purpose, 'consent_reference_mismatch');
        }

        return new ConsentRecord($value['id'], $value['actor_id'], $student, $type, $school, $value['policy_version'], $value['granted'], $value['granted_at']);
    }

    private function unavailable(string $purpose, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.identity.'.$purpose, 'identity', 'wire:'.$reason);
    }
}
