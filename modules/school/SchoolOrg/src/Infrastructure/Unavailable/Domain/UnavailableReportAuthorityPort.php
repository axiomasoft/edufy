<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\ReportAuthorityPort;

final readonly class UnavailableReportAuthorityPort implements ReportAuthorityPort
{
    public function authorizePrincipalAndAction(
        string $actorId,
        string $schoolId,
        string $action,
        array $objectScope,
        array $credentialEnvelope = [],
    ): array {
        throw new CapabilityUnavailable(
            'school.report.authority',
            'school',
            'current_report_principal_assignment_protocol_unavailable',
        );
    }
}
