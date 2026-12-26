<?php

declare(strict_types=1);

namespace Marketplace\Domain\Market\Services;

use Carbon\CarbonImmutable;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Marketplace\Domain\Market\Enums\MktLedgerEntryType;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;

final readonly class SettlementStatement
{
    /**
     * @return list<array{
     *     id: string,
     *     entry_type: string,
     *     delta: string,
     *     balance_after: string,
     *     purchase_id: string|null,
     *     created_at: CarbonImmutable,
     * }>
     */
    public function entriesForAuthor(
        string $authorProfileId,
        string $currency,
        ?CarbonImmutable $from = null,
        ?CarbonImmutable $to = null,
    ): array {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.settlementstatement.entriesForAuthor', 'commerce');
        $query = MktAuthorLedgerEntry::query()
            ->where('author_profile_id', $authorProfileId)
            ->where('currency', $currency)
            ->orderBy('created_at')
            ->orderBy('id');

        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }

        if ($to !== null) {
            $query->where('created_at', '<=', $to);
        }

        return array_values($query->get()->map(fn (MktAuthorLedgerEntry $entry): array => [
            'id' => $entry->id,
            'entry_type' => $this->entryType($entry->entry_type),
            'delta' => $entry->delta,
            'balance_after' => $entry->balance_after,
            'purchase_id' => $entry->purchase_id,
            'created_at' => $entry->created_at,
        ])->all());
    }

    public function closingBalance(string $authorProfileId, string $currency): string
    {
        RuntimeOwnerAdmission::requireFor('commerce.domain.market.services.settlementstatement.closingBalance', 'commerce');
        $balance = MktAuthorLedgerEntry::query()
            ->where('author_profile_id', $authorProfileId)
            ->where('currency', $currency)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('balance_after');

        return is_string($balance) || is_numeric($balance) ? (string) $balance : '0.00';
    }

    private function entryType(MktLedgerEntryType $type): string
    {
        return $type->value;
    }
}
