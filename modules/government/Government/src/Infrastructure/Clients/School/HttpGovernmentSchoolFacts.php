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
        $facts = $this->read('daily_facts', $schoolId, ['school_id' => $schoolId, 'day' => $day, 'min_cell' => max(1, min(100, ($this->minCell)()))], [$day, $day], 'daily_dashboard');

        return is_array($facts) ? $facts : throw $this->violation('daily_facts');
    }

    public function academicYearOn(string $schoolId, string $date): ?array
    {
        $facts = $this->read('academic_year_on', $schoolId, ['school_id' => $schoolId, 'date' => $date], [$date, $date], 'academic_year');

        return $facts === null || is_array($facts) ? $facts : throw $this->violation('academic_year_on');
    }

    public function contingentCounts(string $schoolId, string $snapshotDate, string $yearStart): array
    {
        $facts = $this->read('contingent_counts', $schoolId, ['school_id' => $schoolId, 'snapshot_date' => $snapshotDate, 'year_start' => $yearStart], [$yearStart, $snapshotDate], 'contingent_counts');

        return is_array($facts) ? $facts : throw $this->violation('contingent_counts');
    }

    public function reportCounts(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array
    {
        $facts = $this->read('report_counts', $schoolId, ['school_id' => $schoolId, 'academic_year_id' => $academicYearId, 'snapshot_date' => $snapshotDate, 'year_start' => $yearStart], [$yearStart, $snapshotDate], 'report_counts');

        return is_array($facts) ? $facts : throw $this->violation('report_counts');
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{string, string}  $period
     */
    private function read(string $operation, string $schoolId, array $payload, array $period, string $form): mixed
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

        return $answer['facts'] ?? null;
    }

    private function violation(string $operation): CapabilityUnavailable
    {
        return new CapabilityUnavailable('government.school.government_school_facts.'.$operation, 'school', 'wire:contract_violation:meta');
    }
}
