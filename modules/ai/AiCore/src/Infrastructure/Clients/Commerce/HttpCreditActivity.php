<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Clients\Commerce;

use AiCore\Application\Ports\Commerce\CreditEntryData;
use AiCore\Application\Ports\Commerce\CreditEntryType;
use AiCore\Application\Ports\Commerce\CreditLedgerQuery;
use AiCore\Infrastructure\Unavailable\CommerceCreditLedgerQuery;
use DateTimeImmutable;
use DateTimeInterface;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Read-only current school ledger pages. Legacy repair selectors remain explicitly unavailable. */
final readonly class HttpCreditActivity implements CreditLedgerQuery
{
    public function __construct(private WireClient $wire, private TenantContext $tenant, private int $maxPages = 1000) {}

    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): iterable
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school' || ! Str::isUuid($accountId)) {
            throw $this->unavailable('explicit_school_and_account_required');
        }
        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidArgumentException('Reporting window is reversed.');
        }

        $after = 0;
        $frontier = null;
        for ($number = 0; $number < $this->maxPages; $number++) {
            $this->tenant->assertKey(new TenantKey('school', $scope->id));
            $reply = $this->wire->call('commerce.credit_ledger_query.entries_for', [
                'account_id' => $accountId, 'from' => $from?->format('Y-m-d\TH:i:s.uP'), 'to' => $to?->format('Y-m-d\TH:i:s.uP'),
                'after_seq' => $after, 'through_seq' => $frontier, 'limit' => 500,
            ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
                'type' => 'school', 'owner' => 'commerce', 'id' => $scope->id, 'purpose' => 'ai.credit_spend_report',
            ]));
            if (! $reply->ok() || $reply->pending() || ! is_array($reply->data['result'] ?? null)) {
                throw $this->unavailable($reply->error?->value ?? 'contract_violation');
            }
            $page = $reply->data['result'];
            if (($frontier !== null && $frontier !== $page['through_seq']) || $page['through_seq'] < $after) {
                throw $this->unavailable('snapshot_changed');
            }
            $frontier = $page['through_seq'];
            $last = $after;
            $entries = [];
            foreach ($page['entries'] as $row) {
                $at = new DateTimeImmutable($row['created_at']);
                if ($row['account_id'] !== $accountId || $row['seq'] <= $last || $row['seq'] > $frontier
                    || ($from !== null && $at < $from) || ($to !== null && $at > $to)) {
                    throw $this->unavailable('entry_reference_sequence_or_window_mismatch');
                }
                $last = $row['seq'];
                $entries[] = new CreditEntryData($row['id'], $accountId, $row['prev_entry_id'], $row['seq'], $row['delta'], $row['balance_after'],
                    CreditEntryType::from($row['entry_type']), $at, $row['reference_type'], $row['reference_id']);
            }
            $next = $page['next_after_seq'];
            if ($next !== null && ($entries === [] || $next !== $last || $next <= $after)) {
                throw $this->unavailable('cursor_not_advancing');
            }
            yield from $entries;
            if ($next === null) {
                return;
            }
            $after = $next;
        }
        throw $this->unavailable('page_budget_exhausted');
    }

    public function consumeEntryId(string $referenceType, string $referenceId): ?string
    {
        return (new CommerceCreditLedgerQuery)->consumeEntryId($referenceType, $referenceId);
    }

    public function chunkConsumeEntriesByReferenceType(string $referenceType, int $size, callable $callback): void
    {
        (new CommerceCreditLedgerQuery)->chunkConsumeEntriesByReferenceType($referenceType, $size, $callback);
    }

    public function schoolHolderId(string $accountId): ?string
    {
        return (new CommerceCreditLedgerQuery)->schoolHolderId($accountId);
    }

    private function unavailable(string $reason): CapabilityUnavailable
    {
        return new CapabilityUnavailable('ai.commerce.credit_ledger_query.entriesFor', 'commerce', 'wire:'.$reason);
    }
}
