<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Detectors;

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Ledger\LedgerTailLocator;

final readonly class ChainBreakDetector
{
    public function __construct(private LedgerTailLocator|false|null $tails = null) {}

    /** @return list<string> */
    public function accountIds(): array
    {
        $violations = [];

        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.detectors.chainbreakdetector.accountIds');
        CreditAccount::query()->orderBy('id')->chunkById(100, function ($accounts) use (&$violations): void {
            foreach ($accounts as $account) {
                if ($this->hasChainBreak(account: $account)) {
                    $violations[] = (string) $account->id;
                }
            }
        });

        return $violations;
    }

    private function hasChainBreak(CreditAccount $account): bool
    {
        $lastEntry = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tails, \Billing\Infrastructure\Ledger\LedgerTailLocator::class)->tail(accountId: (string) $account->id);

        $expectedBalance = $lastEntry !== null ? (string) $lastEntry->balance_after : '0.0000';
        if (bccomp((string) $account->balance, $expectedBalance, 4) !== 0) {
            return true;
        }

        $previousEntryId = null;
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.detectors.chainbreakdetector.hasChainBreak');
        foreach (CreditEntry::query()->where('account_id', $account->id)->orderBy('seq')->get() as $entry) {
            if ($previousEntryId !== null && $entry->prev_entry_id !== $previousEntryId) {
                return true;
            }

            $previousEntryId = $entry->id;
        }

        return false;
    }
}
