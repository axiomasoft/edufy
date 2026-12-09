<?php

declare(strict_types=1);

namespace Marketplace\Contracts\Purchase;

final readonly class PurchaseAdmissionDecision
{
    public function __construct(
        public bool $allowed,
        public ?string $reason = null,
        public ?int $studentAge = null,
        public ?string $listingKind = null,
    ) {}
}
