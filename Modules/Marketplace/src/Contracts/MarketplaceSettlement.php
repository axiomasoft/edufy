<?php

declare(strict_types=1);

namespace Marketplace\Contracts;

interface MarketplaceSettlement
{
    /**
     * @return list<array{
     *     id: string,
     *     entry_type: string,
     *     delta: string,
     *     balance_after: string,
     *     purchase_id: string|null,
     *     created_at: \Carbon\CarbonImmutable,
     * }>
     */
    public function statementEntries(
        string $authorProfileId,
        string $currency,
        ?\DateTimeInterface $from = null,
        ?\DateTimeInterface $to = null,
    ): array;

    public function closingBalance(string $authorProfileId, string $currency): string;
}
