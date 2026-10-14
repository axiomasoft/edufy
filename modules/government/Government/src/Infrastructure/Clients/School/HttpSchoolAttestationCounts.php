<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\School;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Government\Application\Ports\School\SchoolAttestationCountsReader;

/** C2.2: aggregate GIA counts from the school owner (school.school_attestation_counts_reader.counts); fails closed. */
final readonly class HttpSchoolAttestationCounts implements SchoolAttestationCountsReader
{
    /** @param Closure(string, string): CallContext $context */
    public function __construct(private WireClient $client, private Closure $context) {}

    public function counts(string $schoolId, string $academicYearId, string $yearStart, string $snapshotDate): array
    {
        $result = $this->client->call('school.school_attestation_counts_reader.counts',
            ['school_id' => $schoolId, 'academic_year_id' => $academicYearId, 'year_start' => $yearStart, 'snapshot_date' => $snapshotDate],
            ($this->context)($schoolId, 'school_attestation_counts_reader.counts'));
        $counts = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($counts) || ! is_int($counts['gia_participants_count'] ?? null) || ! is_int($counts['gia_passed_count'] ?? null)) {
            throw new CapabilityUnavailable('government.school.school_attestation_counts_reader.counts', 'school',
                'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }

        return ['gia_participants_count' => $counts['gia_participants_count'], 'gia_passed_count' => $counts['gia_passed_count']];
    }
}
