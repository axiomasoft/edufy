<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\ConsentRecord;
use DateTimeImmutable;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;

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
        $rows = is_array($data) ? ($data['consents'] ?? null) : null;
        if (! $result->ok() || $result->pending() || ! is_array($rows) || ! array_is_list($rows) || count($rows) !== 1
            || ! is_array($rows[0]) || ($rows[0]['type'] ?? null) !== $type || ! array_key_exists('current', $rows[0])
            || ! is_array($data['revocations'] ?? null) || ! array_is_list($data['revocations'])) {
            throw $this->unavailable($purpose, $result->error->value ?? 'contract_violation');
        }
        $row = $rows[0];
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
            || ! array_key_exists('school_id', $value) || $value['school_id'] !== $school || ! is_bool($value['granted'] ?? null)
            || ! is_string($value['id'] ?? null) || ! Str::isUuid($value['id'])
            || ! is_string($value['actor_id'] ?? null) || ! Str::isUuid($value['actor_id'])
            || ! is_string($value['policy_version'] ?? null) || trim($value['policy_version']) === ''
            || ! $this->timestamp($value['granted_at'] ?? null)) {
            throw $this->unavailable($purpose, 'consent_reference_mismatch');
        }

        return new ConsentRecord($value['id'], $value['actor_id'], $student, $type, $school, $value['policy_version'], $value['granted'], $value['granted_at']);
    }

    private function timestamp(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $value) !== 1) {
            return false;
        }
        try {
            new DateTimeImmutable($value);

            return DateTimeImmutable::getLastErrors() === false;
        } catch (\Exception) {
            return false;
        }
    }

    private function unavailable(string $purpose, string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.identity.'.$purpose, 'identity', 'wire:'.$reason);
    }
}
