<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Erasure;

use DateTimeImmutable;

final readonly class SubjectErasureAuthorizationDecision
{
    /** @param list<array{hold_id: string, reason: string, space_id?: string|null, expires_at?: string|null}> $holds */
    public function __construct(
        public bool $authorized,
        public bool $held,
        public ?string $reason,
        public ?string $authorizationId,
        public array $holds = [],
        public ?DateTimeImmutable $expiresAt = null,
    ) {}
}
