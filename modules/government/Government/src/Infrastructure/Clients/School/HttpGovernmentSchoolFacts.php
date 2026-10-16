<?php

declare(strict_types=1);

namespace Government\Infrastructure\Clients\School;

use Closure;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Government\Application\Ports\School\GovernmentSchoolFacts;

/**
 * C1.2: school facts arrive already suppressed by the school (daily min_cell = the platform aggregate threshold) with
 * provenance meta. The adapter accepts an answer only when its meta names the requested school, period and form;
 * anything else (or no answer) fails closed with CapabilityUnavailable naming the owner.
 */
final readonly class HttpGovernmentSchoolFacts implements GovernmentSchoolFacts
{
    /**
     * @param  Closure(string, string): CallContext  $context  school scope of the school the facts are about
     * @param  Closure(): int  $minCell  current aggregate suppression threshold
     */
    public function __construct(private WireClient $client, private Closure $context, private Closure $minCell) {}

    public function dailyFacts(string $schoolId, string $day): array
    {
        $meta = null;
        $facts = $this->read('daily_facts', $schoolId, ['school_id' => $schoolId, 'day' => $day, 'min_cell' => max(1, min(100, ($this->minCell)()))], [$day, $day], 'daily_dashboard', $meta);

        if (! is_array($facts) || ! is_array($meta) || ! in_array($meta['completeness'] ?? null, ['complete', 'partial', 'missing'], true)) {
            throw $this->violation('daily_facts');
        }

        return [...$facts, 'source_provenance' => $meta];
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        $facts = $this->read('academic_year_on', $schoolId, ['school_id' => $schoolId, 'date' => $date], [$date, $date], 'academic_year');

        return $facts === null || is_array($facts) ? $facts : throw $this->violation('academic_year_on');
    }

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        return $this->contingentCountsWithMeta($schoolId, $snapshotDate, $yearStart)['facts'];
    }

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        return $this->reportCountsWithMeta($schoolId, $academicYearId, $snapshotDate, $yearStart)['facts'];
    }

    public function contingentCountsWithMeta(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        return $this->withMeta('contingent_counts', $schoolId, ['school_id' => $schoolId, 'snapshot_date' => $snapshotDate, 'year_start' => $yearStart], [$yearStart, $snapshotDate]);
    }

    public function reportCountsWithMeta(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        return $this->withMeta('report_counts', $schoolId, ['school_id' => $schoolId, 'academic_year_id' => $academicYearId, 'snapshot_date' => $snapshotDate, 'year_start' => $yearStart], [$yearStart, $snapshotDate]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{string, string}  $period
     * @return array{facts: array<string, mixed>, meta: array{completeness: string, revision: string, as_of: string, computed_at: string, generation: int}}
     */
    private function withMeta(string $operation, string $schoolId, array $payload, array $period): array
    {
        $meta = null;
        $facts = $this->read($operation, $schoolId, $payload, $period, $operation, $meta);
        if (! is_array($facts) || ! is_array($meta) || ! in_array($meta['completeness'] ?? null, ['complete', 'partial', 'missing'], true)
            || ! is_string($meta['revision'] ?? null) || ! is_string($meta['as_of'] ?? null) || ! is_string($meta['computed_at'] ?? null) || ! is_int($meta['generation'] ?? null)) {
            throw $this->violation($operation);
        }

        return ['facts' => $facts, 'meta' => ['completeness' => $meta['completeness'], 'revision' => $meta['revision'], 'as_of' => $meta['as_of'],
            'computed_at' => $meta['computed_at'], 'generation' => $meta['generation']]];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{string, string}  $period
     */
    private function read(string $operation, string $schoolId, array $payload, array $period, string $form, ?array &$metaOut = null): mixed
    {
        $result = $this->client->call('school.government_school_facts.'.$operation, $payload, ($this->context)($schoolId, 'government_school_facts.'.$operation));
        $answer = $result->ok() && is_array($result->data) ? ($result->data['result'] ?? null) : null;
        if (! is_array($answer)) {
            throw new CapabilityUnavailable('government.school.government_school_facts.'.$operation, 'school',
                'wire:'.($result->error->value ?? 'contract_violation').':'.$result->outcome->value);
        }
        $meta = $answer['meta'] ?? null;
        if (! is_array($meta) || ($meta['school_id'] ?? null) !== $schoolId || ($meta['form'] ?? null) !== $form
            || ($meta['period'] ?? null) !== ['from' => $period[0], 'to' => $period[1]]) {
            throw $this->violation($operation);
        }
        $metaOut = $meta;

        return $answer['facts'] ?? null;
    }

    private function violation(string $operation): CapabilityUnavailable
    {
        return new CapabilityUnavailable('government.school.government_school_facts.'.$operation, 'school', 'wire:contract_violation:meta');
    }
}
