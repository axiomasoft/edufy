<?php

declare(strict_types=1);

namespace Billing\Application\Ledger;

use Billing\Contracts\CreditAccountResolver;
use Billing\Contracts\CreditEntryData;
use Billing\Contracts\CreditGateSubject;
use Billing\Domain\Models\CreditEntry;
use DateTimeInterface;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/** Existing school-account activity, read in bounded pages of the immutable owner ledger. */
final readonly class ReadSchoolCreditActivity
{
    public function __construct(private CreditAccountResolver $accounts, private TenantContext $tenant) {}

    public function accountId(string $schoolId): ?string
    {
        $this->tenant->assertKey(TenantKey::platform());

        return $this->accounts->resolve(new CreditGateSubject(schoolId: $schoolId));
    }

    /** @return array{entries: list<CreditEntryData>, through_seq: int, next_after_seq: ?int} */
    public function entries(string $schoolId, string $accountId, ?DateTimeInterface $from, ?DateTimeInterface $to, int $afterSeq, ?int $throughSeq, int $limit): array
    {
        if ($limit < 1 || $limit > 500 || $afterSeq < 0 || ($throughSeq !== null && $throughSeq < $afterSeq)
            || ($from !== null && $to !== null && $from > $to)) {
            throw new InvalidArgumentException('Invalid bounded ledger window.');
        }
        if ($this->accountId($schoolId) !== $accountId) {
            throw new AuthorizationException('The account does not belong to the scoped school.');
        }
        $base = CreditEntry::query()->where('account_id', $accountId);
        $through = $throughSeq ?? (int) (clone $base)->max('seq');
        $query = $base->where('seq', '>', $afterSeq)->where('seq', '<=', $through)->orderBy('seq');
        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }
        if ($to !== null) {
            $query->where('created_at', '<=', $to);
        }
        $rows = $query->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $page = $rows->take($limit);

        return ['entries' => array_values($page->map(fn (CreditEntry $entry): CreditEntryData => $entry->toData())->all()),
            'through_seq' => $through, 'next_after_seq' => $more ? (int) $page->last()->seq : null];
    }
}
