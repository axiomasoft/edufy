<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\SchoolProcessPolicyPort;

final readonly class UnavailableSchoolProcessPolicyPort implements SchoolProcessPolicyPort
{
    public function validateProcessPolicy(
        string $schoolId,
        string $processKind,
        string $templateKey,
        int $templateVersion,
        string $purpose,
        array $audienceScope,
    ): array {
        throw new CapabilityUnavailable(
            'school.process.policy',
            'school',
            'school_process_policy_unavailable',
        );
    }
}
