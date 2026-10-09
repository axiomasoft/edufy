<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/** Local consumer copy of Billing/Contracts/CreditEntryDraft (owner: commerce); disposition pending:C4.1 (A2.4). */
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
