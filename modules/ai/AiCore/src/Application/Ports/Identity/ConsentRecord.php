<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Identity;

/** Identity-owned evidence returned by identity.consent.read; this consumer never writes consent. */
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
