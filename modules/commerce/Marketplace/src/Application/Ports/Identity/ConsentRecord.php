<?php

declare(strict_types=1);

namespace Marketplace\Application\Ports\Identity;

/** Local consumer copy of Identity/Contracts/ConsentRecord (owner: identity); owner protocol integration pending. */
final readonly class ConsentRecord
{
    public function __construct(
        public string $id,
        public string $actorId,
        public string $studentId,
        public string $type,
        public ?string $schoolId,
        public string $policyVersion,
        public bool $granted,
        public string $grantedAt,
    ) {}
}
