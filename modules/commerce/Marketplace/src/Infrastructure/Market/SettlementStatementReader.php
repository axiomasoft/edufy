<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Marketplace\Contracts\MarketplaceSettlement;
use Marketplace\Domain\Market\Services\SettlementStatement;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class SettlementStatementReader implements MarketplaceSettlement
{
    public function __construct(private SettlementStatement|false|null $statement = null) {}

    public function statementEntries(
        string $authorProfileId,
        string $currency,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null,
    ): array {
        return OwnerAdmission::resolve($this->statement, SettlementStatement::class)->entriesForAuthor(
            authorProfileId: $authorProfileId,
            currency: $currency,
            from: $from === null ? null : CarbonImmutable::instance($from),
            to: $to === null ? null : CarbonImmutable::instance($to),
        );
    }

    public function closingBalance(string $authorProfileId, string $currency): string
    {
        return OwnerAdmission::resolve($this->statement, SettlementStatement::class)->closingBalance(authorProfileId: $authorProfileId, currency: $currency);
    }
}
