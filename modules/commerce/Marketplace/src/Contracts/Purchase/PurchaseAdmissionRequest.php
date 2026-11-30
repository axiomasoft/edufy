<?php

declare(strict_types=1);

namespace Marketplace\Contracts\Purchase;

final readonly class PurchaseAdmissionRequest
{
    public function __construct(
        public string $sellableKind,
        public string $sellableId,
        public ?string $buyerId,
        public ?string $studentId = null,
        public ?string $targetSegment = null,
        public ?string $schoolId = null,
    ) {}
}
