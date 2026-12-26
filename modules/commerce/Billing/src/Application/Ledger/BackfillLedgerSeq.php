<?php

declare(strict_types=1);

namespace Billing\Application\Ledger;

use Billing\Domain\Models\CreditAccount;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Deterministic seq backfill by prev_entry_id walk. Does not sort leftovers by created_at.
 */
final readonly class BackfillLedgerSeq
{
    /**
     * @return array{
     *     accounts: int,
     *     assigned: int,
     *     already_matching: int,
     *     null_seq: int,
     *     broken: list<array{account_id: string, reason: string}>
     * }
     */
    public function inspect(): array
    {
        $assigned = 0;
        $matching = 0;
        $nullSeq = 0;
        $broken = [];
        $accounts = 0;

        RuntimeOwnerAdmission::requireFor('commerce.application.ledger.backfillledgerseq.inspect', 'commerce');
        CreditAccount::query()->orderBy('id')->chunkById(100, function ($chunk) use (&$assigned, &$matching, &$nullSeq, &$broken, &$accounts): void {
            foreach ($chunk as $account) {
                $accounts++;
                $plan = $this->planForAccount(accountId: (string) $account->id);
                if ($plan['reason'] !== null) {
                    $broken[] = ['account_id' => (string) $account->id, 'reason' => $plan['reason']];

                    continue;
                }

                foreach ($plan['assignments'] as $id => $seq) {
                    $stored = $plan['stored'][$id] ?? null;
                    if ($stored === null) {
                        $nullSeq++;
                        $assigned++;
                    } elseif ($stored === $seq) {
                        $matching++;
                    } else {
                        $assigned++;
                    }
                }
            }
        });

        return [
            'accounts' => $accounts,
            'assigned' => $assigned,
            'already_matching' => $matching,
            'null_seq' => $nullSeq,
            'broken' => $broken,
        ];
    }

    /**
     * Fill NULL seq from the prev_entry_id walk. Stops without writing when any account is broken.
     *
     * @return array{updated: int, accounts: int}
     */
    public function apply(): array
    {
        $report = $this->inspect();
        if ($report['broken'] !== []) {
            $first = $report['broken'][0];

            throw new LogicException("Ledger seq backfill stopped on broken chain account [{$first['account_id']}]: {$first['reason']}.");
        }

        $updated = 0;

        RuntimeOwnerAdmission::requireFor('commerce.application.ledger.backfillledgerseq.apply', 'commerce');
        DB::statement('ALTER TABLE bil_credit_entries DISABLE TRIGGER bil_credit_entries_append_only_trigger');

        try {
            CreditAccount::query()->orderBy('id')->chunkById(100, function ($chunk) use (&$updated): void {
                foreach ($chunk as $account) {
                    $plan = $this->planForAccount(accountId: (string) $account->id);
                    foreach ($plan['assignments'] as $id => $seq) {
                        $stored = $plan['stored'][$id] ?? null;
                        if ($stored !== null) {
                            continue;
                        }

                        $updated += DB::table('bil_credit_entries')
                            ->where('id', $id)
                            ->whereNull('seq')
                            ->update(['seq' => $seq]);
                    }
                }
            });
        } finally {
            DB::statement('ALTER TABLE bil_credit_entries ENABLE TRIGGER bil_credit_entries_append_only_trigger');
        }

        return ['updated' => $updated, 'accounts' => $report['accounts']];
    }

    /**
     * @return array{
     *     reason: string|null,
     *     assignments: array<string, int>,
     *     stored: array<string, int|null>
     * }
     */
    public function planForAccount(string $accountId): array
    {
        RuntimeOwnerAdmission::requireFor('commerce.application.ledger.backfillledgerseq.planForAccount', 'commerce');
        $entries = DB::table('bil_credit_entries')
            ->where('account_id', $accountId)
            ->get(['id', 'prev_entry_id', 'seq']);

        if ($entries->isEmpty()) {
            return ['reason' => null, 'assignments' => [], 'stored' => []];
        }

        $stored = [];
        $successors = [];
        foreach ($entries as $entry) {
            $id = ModelSnapshot::stringValue($entry->id);
            $stored[$id] = $entry->seq === null ? null : ModelSnapshot::intFromScalar($entry->seq);
            if ($entry->prev_entry_id !== null) {
                $successors[ModelSnapshot::stringValue($entry->prev_entry_id)][] = $entry;
            }
        }

        $genesis = $entries->where('prev_entry_id', null)->values();
        if ($genesis->count() !== 1) {
            return [
                'reason' => $genesis->isEmpty() ? 'missing_genesis' : 'multiple_genesis',
                'assignments' => [],
                'stored' => $stored,
            ];
        }

        $assignments = [];
        $visited = [];
        $current = $genesis[0];
        $seq = 1;

        while ($current !== null) {
            $currentId = ModelSnapshot::stringValue($current->id);
            if (isset($visited[$currentId])) {
                return ['reason' => 'cycle', 'assignments' => [], 'stored' => $stored];
            }

            $visited[$currentId] = true;
            $assignments[$currentId] = $seq;
            $next = $successors[$currentId] ?? [];
            if (count($next) > 1) {
                return ['reason' => 'branch', 'assignments' => [], 'stored' => $stored];
            }

            $current = $next[0] ?? null;
            $seq++;
        }

        if (count($visited) !== $entries->count()) {
            return ['reason' => 'disconnected', 'assignments' => [], 'stored' => $stored];
        }

        return ['reason' => null, 'assignments' => $assignments, 'stored' => $stored];
    }
}
