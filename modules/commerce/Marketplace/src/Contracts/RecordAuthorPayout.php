<?php

declare(strict_types=1);

namespace Marketplace\Contracts;

interface RecordAuthorPayout
{
    /**
     * Records an already-confirmed external payout; it never calls a payment provider.
     *
     * @param  array<string, mixed>  $reference
     */
    public function recordConfirmed(
        string $actorId,
        string $authorId,
        string $referenceKey,
        array $reference,
        string $currency,
        string $amount,
    ): string;
}
