<?php

declare(strict_types=1);

namespace Billing\Application\Ledger;

use Billing\Domain\Models\BalanceCheckpoint;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Infrastructure\Ledger\LedgerQueryRepository;
use Billing\Infrastructure\Ledger\LedgerTailLocator;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use Billing\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class WriteCheckpoints
{
    public function __construct(
        private LedgerQueryRepository|false|null $query = null,
        private LedgerTailLocator|false|null $tails = null,
        private SettingsPort|false|null $settings = null,
    ) {}

    /** @return array{written:int, skipped:int} */
    public function execute(?DateTimeImmutable $asOf = null): array
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.ledger.writecheckpoints.execute');
        $asOf ??= new DateTimeImmutable;
        $cadenceHours = ModelSnapshot::intFromScalar(
            \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->settings, \Billing\Application\Ports\Platform\SettingsPort::class)->resolve(key: 'billing.checkpoint_cadence_hours'),
        );
        $windowStart = $asOf->modify("-{$cadenceHours} hours");
        $written = 0;
        $skipped = 0;

        CreditAccount::query()->orderBy('id')->chunkById(100, function ($accounts) use ($asOf, $windowStart, &$written, &$skipped): void {
            foreach ($accounts as $account) {
                $result = $this->writeForAccount(accountId: (string) $account->id, asOf: $asOf, windowStart: $windowStart);
                $written += $result['written'];
                $skipped += $result['skipped'];
            }
        });

        return ['written' => $written, 'skipped' => $skipped];
    }

    /** @return array{written:int, skipped:int} */
    public function writeForAccount(string $accountId, DateTimeImmutable $asOf, DateTimeImmutable $windowStart): array
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.ledger.writecheckpoints.writeForAccount');
        return DB::transaction(function () use ($accountId, $asOf, $windowStart): array {
            $account = CreditAccount::query()->whereKey($accountId)->lockForUpdate()->firstOrFail();
            $lastCheckpoint = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->query, \Billing\Infrastructure\Ledger\LedgerQueryRepository::class)->lastCheckpoint(accountId: $accountId);

            if ($lastCheckpoint !== null && $lastCheckpoint->asOf >= $windowStart) {
                return ['written' => 0, 'skipped' => 1];
            }

            $tail = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tails, \Billing\Infrastructure\Ledger\LedgerTailLocator::class)->tail(accountId: $accountId);
            $lastSeq = $tail === null ? 0 : $tail->seq;

            if ($lastCheckpoint !== null && $lastCheckpoint->lastSeq === $lastSeq) {
                return ['written' => 0, 'skipped' => 1];
            }

            $tailSum = '0.0000';
            if ($lastCheckpoint !== null) {
                $tailSum = ModelSnapshot::numericFromScalar(
                    CreditEntry::query()
                        ->where('account_id', $accountId)
                        ->where('seq', '>', $lastCheckpoint->lastSeq)
                        ->sum('delta'),
                );
                $expected = bcadd($lastCheckpoint->snapshotBalance, $tailSum, 4);
            } else {
                $expected = $account->balance;
            }

            if (bccomp($expected, (string) $account->balance, 4) !== 0) {
                throw new LogicException("Checkpoint drift for account [{$accountId}].");
            }

            BalanceCheckpoint::query()->create([
                'account_id' => $accountId,
                'as_of' => $asOf,
                'snapshot_balance' => $account->balance,
                'last_seq' => $lastSeq,
                'last_entry_id' => $tail?->id,
            ]);

            return ['written' => 1, 'skipped' => 0];
        });
    }
}
