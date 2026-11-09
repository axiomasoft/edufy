<?php

declare(strict_types=1);

namespace Edufy\Kernel\Audit;

use DateTimeImmutable;

final readonly class AuditRecord
{
    /** @param array<string, mixed>|null $payload */
    public function __construct(
        public string $action,
        public ?string $actorId = null,
        public ?string $actorRole = null,
        public ?string $panel = null,
        public ?string $schoolId = null,
        public string $accessKind = 'write',
        public ?string $objectType = null,
        public ?string $objectId = null,
        public ?string $scopeType = null,
        public ?string $scopeId = null,
        public ?array $payload = null,
        public ?string $ip = null,
        public ?DateTimeImmutable $createdAt = null,
    ) {}
}
