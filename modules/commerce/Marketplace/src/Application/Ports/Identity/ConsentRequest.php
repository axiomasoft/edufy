<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentRequest (owner: identity); disposition pending:B2.1 (A2.4). */
final readonly class ConsentRequest
{
    public function __construct(
        public string $actorId,
        public string $studentId,
        public string $type,
        public ConsentScope $scope,
        public ?string $schoolId,
        public string $policyVersion,
        public ?string $ip = null,
        public ?string $userAgent = null,
        public ?string $evidenceHash = null,
        public ?int $selfConsentAge = null,
        public ?string $scopeType = null,
        public ?string $scopeId = null,
    ) {}
}
