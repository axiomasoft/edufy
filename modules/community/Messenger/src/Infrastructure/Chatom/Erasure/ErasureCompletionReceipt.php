<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Erasure;

use DateTimeImmutable;

final readonly class ErasureCompletionReceipt
{
    /** @param list<string> $spacesScanned */
    public function __construct(
        public string $tenantId,
        public string $requestId,
        public string $authorizationId,
        public string $subjectUserId,
        public string $scopeKind,
        public array $spacesScanned,
        public int $messagesPurged,
        public int $tombstonesWritten,
        public DateTimeImmutable $completedAt,
    ) {}
}
