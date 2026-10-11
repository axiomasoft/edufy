<?php

declare(strict_types=1);

namespace Journal\Tests\Support;

use Contingent\Application\Ports\Identity\CanonicalAccountResolver as ContingentCanonicalAccountResolver;
use Illuminate\Support\Facades\DB;
use Journal\Application\Ports\Identity\CanonicalAccountResolver;
use LogicException;

/**
 * C1.1: the identity owner serves no identity.canonical_account_resolver.{effective_id,history_ids} handler yet, so
 * production fails closed (Unavailable\IdentityCanonicalAccountResolver in Journal and Contingent). Journal scenarios
 * (and the Contingent education reader they use) script that owner answer:
 * an account is its own history unless merge() declares an older id. assertWritable stays the real K1 function.
 */
final class ScriptedAccountHistory implements CanonicalAccountResolver, ContingentCanonicalAccountResolver
{
    /** @var array<string, list<string>> */
    private array $history = [];

    public static function current(): self
    {
        if (app()->bound(self::class)) {
            /** @var self $current */
            $current = app(self::class);

            return $current;
        }
        $history = new self;
        app()->instance(self::class, $history);
        app()->instance(CanonicalAccountResolver::class, $history);
        app()->instance(ContingentCanonicalAccountResolver::class, $history);

        return $history;
    }

    public function merge(string $survivor, string $merged): void
    {
        $this->history[$survivor] = [...($this->history[$survivor] ?? []), $merged];
    }

    public function effectiveId(string $userId): string
    {
        foreach ($this->history as $survivor => $merged) {
            if (in_array($userId, $merged, true)) {
                return $survivor;
            }
        }

        return $userId;
    }

    public function historyIds(string $userId): array
    {
        $effective = $this->effectiveId($userId);

        return array_values(array_unique([$effective, ...($this->history[$effective] ?? [])]));
    }

    public function assertWritable(string $userId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Canonical reference guard requires an open transaction.');
        }
        DB::select('SELECT identity.assert_canonical_reference_v1(?::uuid)', [$userId]);
    }
}
