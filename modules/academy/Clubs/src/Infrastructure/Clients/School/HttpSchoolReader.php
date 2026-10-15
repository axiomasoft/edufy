<?php

declare(strict_types=1);

namespace Clubs\Infrastructure\Clients\School;

use Closure;
use Clubs\Application\Ports\School\SchoolData;
use Clubs\Application\Ports\School\SchoolReader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** C3.1: school facts (timezone, activity) come from school.school_reader.get; an unanswered read fails closed. */
final readonly class HttpSchoolReader implements SchoolReader
{
    private const string CAPABILITY = 'academy.school.school_reader.get';

    /** @param Closure(string, string): CallContext $context school id, purpose */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function get(string $schoolId): ?SchoolData
    {
        $result = $this->client->call('school.school_reader.get', ['school_id' => $schoolId], ($this->context)($schoolId, 'school_reader.get'));
        if (! $result->ok() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'school', 'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        $row = $result->data['result'];
        if ($row === null) {
            return null;
        }
        if (! is_array($row) || ! is_string($row['id'] ?? null) || ! is_string($row['timezone'] ?? null) || ! is_bool($row['is_active'] ?? null)) {
            throw new CapabilityUnavailable(self::CAPABILITY, 'school', 'wire:contract_violation:unknown');
        }

        return new SchoolData($row['id'], $row['timezone'], $row['is_active'],
            is_string($row['country_id'] ?? null) ? $row['country_id'] : null, is_string($row['region_id'] ?? null) ? $row['region_id'] : null);
    }
}
