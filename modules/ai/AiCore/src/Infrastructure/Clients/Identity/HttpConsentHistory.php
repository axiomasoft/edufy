<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\ConsentHistory;
use AiCore\Application\Ports\Identity\ConsentRecord;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

final readonly class HttpConsentHistory implements ConsentHistory
{
    public function __construct(private WireClient $client) {}

    public function revocations(string $studentId, string $type, ?string $schoolId): array
    {
        $result = $this->client->call('identity.consent_history.revocations', ['student_id' => $studentId, 'type' => $type, 'school_id' => $schoolId],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $schoolId, 'purpose' => 'consent_history.revocations']));
        $rows = $result->data['result'] ?? null;
        if (! $result->ok() || $result->pending() || ! is_array($rows) || ! array_is_list($rows)) {
            throw new CapabilityUnavailable('ai.identity.consent_history.revocations', 'identity', 'wire:history_unavailable');
        }
        $records = [];
        foreach ($rows as $row) {
            if (! is_array($row) || $row['student_id'] !== $studentId || $row['type'] !== $type || $row['school_id'] !== $schoolId || $row['granted'] !== false) {
                throw new CapabilityUnavailable('ai.identity.consent_history.revocations', 'identity', 'wire:history_reference_mismatch');
            }
            $records[] = new ConsentRecord($row['id'], $row['actor_id'], $studentId, $type, $schoolId, $row['policy_version'], false, $row['granted_at']);
        }

        return $records;
    }
}
