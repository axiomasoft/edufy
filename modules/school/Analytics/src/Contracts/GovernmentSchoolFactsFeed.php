<?php

declare(strict_types=1);

namespace Analytics\Contracts;

/**
 * what the school hands to Government (school.government_school_facts.*): aggregate facts only, suppressed by the
 * school, each with provenance meta {school_id, period, form, source_version, as_of, computed_at, completeness,
 * revision, generation, suppression}. No person-level field ever leaves.
 *
 * @phpstan-type Meta array{school_id: string, period: array{from: string, to: string}, form: string, source_version: string, as_of: ?string, computed_at: string, completeness: 'complete'|'partial'|'missing', revision: string, generation: int, suppression: array{min_cell: ?int, cells: list<string>}}
 */
interface GovernmentSchoolFactsFeed
{
    public const SOURCE_VERSION = 'school.government_school_facts/1';

    /** @return array{facts: array<string, mixed>, meta: array<string, mixed>} daily vitrine facts, small cells suppressed */
    public function daily(string $schoolId, string $day, int $minCell): array;

    /** @return array{facts: array{id: string, name: string, starts_on: string}|null, meta: array<string, mixed>} */
    public function academicYear(string $schoolId, string $date): array;

    /** @return array{facts: array<string, mixed>, meta: array<string, mixed>} statutory contingent counts at the snapshot */
    public function contingent(string $schoolId, string $snapshotDate, string $yearStart): array;

    /** @return array{facts: array<string, mixed>, meta: array<string, mixed>} statutory report counts, including Journal GIA counts, at the snapshot */
    public function report(string $schoolId, string $academicYearId, string $snapshotDate, string $yearStart): array;
}
