<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

interface SchoolProcessPolicyPort
{
    /**
     * @param  array<string, mixed>  $audienceScope
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     template_sha256: string,
     *     preview_ttl_seconds: int,
     *     hold_active: bool
     * }
     */
    public function validateProcessPolicy(
        string $schoolId,
        string $processKind,
        string $templateKey,
        int $templateVersion,
        string $purpose,
        array $audienceScope,
    ): array;
}
