<?php

declare(strict_types=1);

namespace Billing\Contracts;

final readonly class CreditEntryDraft
{
    /**
     * @param  numeric-string  $delta
     */
    public function __construct(
        public string $accountId,
        public string $delta,
        public CreditEntryType $entryType,
        public ?string $referenceType = null,
        public ?string $referenceId = null,
        public ?int $subscriptionId = null,
        public ?string $periodKey = null,
        public ?string $comment = null,
        public ?string $actorId = null,
    ) {}
}
