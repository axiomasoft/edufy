<?php

declare(strict_types=1);

namespace Analytics\Infrastructure\Clients\Commerce;

use Analytics\Application\Ports\Commerce\CreditAccountResolver;
use Analytics\Application\Ports\Commerce\CreditEntryData;
use Analytics\Application\Ports\Commerce\CreditEntryType;
use Analytics\Application\Ports\Commerce\CreditGateSubject;
use Analytics\Application\Ports\Commerce\CreditLedgerQuery;
use DateTimeImmutable;
use DateTimeInterface;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;

/** Consolidated Commerce reads, prepared for the U6 cutover; current provider bindings stay on the existing adapter. */
final readonly class HttpCreditLedger implements CreditAccountResolver, CreditLedgerQuery
{
    public function __construct(private WireClient $client, private TenantContext $tenant, private int $maxPages = 1000) {}

    public function resolve(CreditGateSubject $subject): ?string
    {
        $school = $this->school('resolve');
        TenantKey::assertColumn($this->tenant, $subject->schoolId);

        return $this->read('commerce.credit_accounts.resolve', ['subject' => [
            'school_id' => $subject->schoolId, 'user_id' => $subject->userId,
        ]], $school, 'resolve');
    }

    /** @return iterable<CreditEntryData> */
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): iterable
    {
        $school = $this->school();
        if ($from !== null && $to !== null && $from > $to) {
            throw $this->unavailable('invalid_window');
        }
        $after = 0;
        $through = null;
        for ($pageNumber = 0; $pageNumber < $this->maxPages; $pageNumber++) {
            $this->tenant->assertKey(new TenantKey('school', $school));
            $page = $this->read('commerce.ledger.read', [
                'account_id' => $accountId, 'from' => $from?->format('Y-m-d\TH:i:s.uP'), 'to' => $to?->format('Y-m-d\TH:i:s.uP'),
                'after_seq' => $after, 'through_seq' => $through, 'limit' => 500, 'reference' => null,
            ], $school);
            if ($page['school_holder_id'] !== $school || $page['consume_entry_id'] !== null) {
                throw $this->unavailable('school_or_reference_mismatch');
            }
            if (($through !== null && $page['through_seq'] !== $through) || $page['through_seq'] < $after) {
                throw $this->unavailable('snapshot_changed');
            }
            $through = $page['through_seq'];
            $last = $after;
            $entries = [];
            foreach ($page['entries'] as $row) {
                if ($row['account_id'] !== $accountId || $row['seq'] <= $last || $row['seq'] > $through) {
                    throw $this->unavailable('entry_reference_or_sequence_mismatch');
                }
                $last = $row['seq'];
                $createdAt = new DateTimeImmutable($row['created_at']);
                if (($from !== null && $createdAt < $from) || ($to !== null && $createdAt > $to)) {
                    throw $this->unavailable('entry_outside_requested_window');
                }
                $entries[] = new CreditEntryData($row['id'], $accountId, $row['prev_entry_id'], $row['seq'], $row['delta'], $row['balance_after'],
                    CreditEntryType::from($row['entry_type']), $createdAt, $row['reference_type'], $row['reference_id']);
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

    private function school(string $method = 'entriesFor'): string
    {
        $scope = $this->tenant->key();
        if ($scope->type !== 'school') {
            throw $this->unavailable('explicit_school_required', $method);
        }

        return $scope->id;
    }

    private function read(string $operation, array $payload, string $school, string $method = 'entriesFor'): mixed
    {
        $result = $this->client->call($operation, $payload, new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'commerce', 'id' => $school, 'purpose' => substr($operation, strlen('commerce.')),
        ]));
        if (! $result->ok() || $result->pending() || ! is_array($result->data) || ! array_key_exists('result', $result->data)) {
            throw $this->unavailable($result->error?->value ?? 'contract_violation', $method);
        }

        return $result->data['result'];
    }

    private function unavailable(string $reason, string $method = 'entriesFor'): CapabilityUnavailable
    {
        return new CapabilityUnavailable($method === 'resolve' ? 'school.commerce.credit_account_resolver.resolve' : 'school.commerce.credit_ledger_query.entriesFor', 'commerce', 'wire:'.$reason);
    }
}
