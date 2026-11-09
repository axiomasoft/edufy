<?php

declare(strict_types=1);

namespace Government\Domain\Ministry\Services;

use Closure;
use Government\Domain\Ministry\ValueObjects\JurisdictionAuthorityCut;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Government-local SQL primitive. It supplies no read/export permission or source/coverage proof. */
final readonly class JurisdictionAuthority
{
    public function capture(): JurisdictionAuthorityCut
    {
        $row = DB::selectOne(<<<'SQL'
SELECT epoch::text, cursor::text,
    last_transaction = pg_current_xact_id_if_assigned() AS uncommitted
FROM government.gov_jurisdiction_authority_epoch WHERE singleton
SQL);
        if ($row === null || $row->uncommitted) {
            throw new LogicException('Government jurisdiction authority cut is unavailable or uncommitted');
        }

        return new JurisdictionAuthorityCut($row->epoch, $row->cursor);
    }

    /** Must precede any history row lock, including the first assignment's empty read. */
    public function lockForMutation(): void
    {
        if (DB::connection()->transactionLevel() < 1) {
            throw new LogicException('Government jurisdiction authority lock requires a transaction');
        }
        if (DB::selectOne('SELECT singleton FROM government.gov_jurisdiction_authority_epoch WHERE singleton FOR UPDATE') === null) {
            throw new LogicException('Government jurisdiction authority epoch is unavailable');
        }
    }

    /** A short local SQL commit fence. Callers must perform IO/preparation before entering it. */
    public function withCurrentCut(JurisdictionAuthorityCut $cut, Closure $write): mixed
    {
        return DB::transaction(function () use ($cut, $write): mixed {
            $this->lockForMutation();
            $this->assertCurrent($cut);
            $result = $write();
            $this->assertCurrent($cut);

            return $result;
        });
    }

    private function assertCurrent(JurisdictionAuthorityCut $cut): void
    {
        if (! $cut->equals($this->capture())) {
            throw new LogicException('Government jurisdiction authority cut is stale');
        }
    }
}
