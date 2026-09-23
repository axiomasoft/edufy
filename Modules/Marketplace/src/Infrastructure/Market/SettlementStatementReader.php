<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Marketplace\Contracts\MarketplaceSettlement;
use Marketplace\Domain\Market\Services\SettlementStatement;

final readonly class SettlementStatementReader implements MarketplaceSettlement
{
    public function __construct(private SettlementStatement $statement) {}

    public function statementEntries(
        string $authorProfileId,
        string $currency,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null,
    ): array {
        return $this->statement->entriesForAuthor(
            authorProfileId: $authorProfileId,
            currency: $currency,
            from: $from === null ? null : CarbonImmutable::instance($from),
            to: $to === null ? null : CarbonImmutable::instance($to),
        );
    }

    public function closingBalance(string $authorProfileId, string $currency): string
    {
        return $this->statement->closingBalance(authorProfileId: $authorProfileId, currency: $currency);
    }
}
