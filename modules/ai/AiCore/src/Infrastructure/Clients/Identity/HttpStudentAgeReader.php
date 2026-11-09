<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Identity;

use AiCore\Application\Ports\Identity\StudentAgeReader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** Age in whole years over identity.principal.resolve (no birth date on the wire); an unclear answer fails closed. */
final readonly class HttpStudentAgeReader implements StudentAgeReader
{
    public function __construct(private WireClient $client) {}

    public function ageYears(string $userId): ?int
    {
        $result = $this->client->call('identity.principal.resolve', ['account_ids' => [$userId]],
            new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => 'principal.resolve']));
        $accounts = $result->data['result']['accounts'] ?? null;
        $row = is_array($accounts) && count($accounts) === 1 ? $accounts[0] : null;
        $years = is_array($row) ? ($row['age']['years'] ?? null) : false;
        if (! $result->ok() || $result->pending() || ! is_array($row) || ($row['account_id'] ?? null) !== $userId || ($years !== null && ! is_int($years))) {
            throw new CapabilityUnavailable('ai.identity.student_age_reader.age_years', 'identity', 'wire:'.($result->error->value ?? 'contract_violation'));
        }

        return $years;
    }
}
