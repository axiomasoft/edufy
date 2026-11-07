<?php

declare(strict_types=1);

namespace Analytics\Contracts;

use SchoolOrg\Contracts\ReportingCaptureCut;

/**
 * M4-M8 policy and baseline authority boundary for Government authoritative reporting source sessions.
 * Production binds UnavailableAuthoritativeSchoolFactsAuthority (fail-closed) until M4-M8 live policy is attached.
 */
interface AuthoritativeSchoolFactsAuthority
{
    /**
     * @param  array<string, mixed>  $selection
     */
    public function assertConsumerAuthorized(string $consumer, string $scope, array $selection): void;

    public function openingBaselineDate(string $schoolId, string $dataset): ?string;

    /**
     * @return array{
     *     completeness: 'complete'|'partial'|'missing'|'unknown_before'|'not_applicable',
     *     closed_at_cursor: ?string,
     *     gaps: list<string>
     * }
     */
    public function periodClosure(string $schoolId, string $dataset, string $from, string $to, ReportingCaptureCut $cut): array;

    public function registrationHash(): string;

    public function isSynthetic(): bool;
}
