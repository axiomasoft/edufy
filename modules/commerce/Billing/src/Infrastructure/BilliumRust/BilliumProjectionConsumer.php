<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\CarrierScope;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Uid\Ulid;

final readonly class BilliumProjectionConsumer
{
    private const array ROUTES = [
        'invoice.issued' => 'billing.invoice.issued',
        'credit_note.issued' => 'billing.credit_note.issued',
        'payment.outcome' => 'billing.payment.outcome',
        'allocation.applied' => 'billing.allocation.applied',
        'allocation.reversed' => 'billing.allocation.reversed',
        'discrepancy.recorded' => 'billing.discrepancy.recorded',
    ];

    /** @param Closure(string,int,int):array<string,mixed> $pull */
    public function __construct(
        private Connection $db,
        private EdufyBilliumRustConfig $config,
        private Closure $pull,
    ) {}

    /** One page plus one bounded gap repair. A persistent gap stays halted for the next poll. */
    public function consume(string $seller): int
    {
        if ($this->db->transactionLevel() !== 0 || $this->db->getPdo()->inTransaction()) {
            throw new LogicException('Event pull requires Tx0');
        }
        $tenant = match (true) {
            preg_match('/\Aseller:(school|ministry):(.+)\z/', $seller, $matches) === 1 => new TenantKey($matches[1], $matches[2]),
            $seller === $this->config->defaultSellerRef => TenantKey::platform(),
            default => throw new DomainException('unsupported_event_seller'),
        };
        $key = ['seller_ref' => $seller];
        $cursor = $this->db->table('commerce.bil_projection_cursors');
        $cursor->insertOrIgnore($key);
        $after = (int) $cursor->where($key)->soleValue('applied_seq');
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $page = ($this->pull)($seller, $after, 100);
            $events = $page['events'] ?? throw new DomainException('invalid_event_page');
            if (! is_array($events) || ! array_is_list($events) || count($events) > 100) {
                throw new DomainException('invalid_event_page');
            }
            $coverage = $this->coverage($page, $after, $seller);
            [$after, $gap] = $this->db->transaction(function () use ($key, $seller, $events, $tenant, $after, $coverage): array {
                $cursor = $this->db->table('commerce.bil_projection_cursors')->where($key);
                $row = $cursor->lockForUpdate()->sole();
                $applied = (int) $row->applied_seq;
                $gap = (bool) $row->halted_gap;
                if ($applied !== $after) {
                    // Another poll committed while this signed page was in flight.
                    return [$applied, $gap];
                }
                foreach ($events as $event) {
                    $seq = (int) $event['journal_seq'];
                    if (($event['seller_ref'] ?? null) !== $seller
                        || ($event['environment'] ?? null) !== $this->config->environment
                        || ($event['tenant_id'] ?? null) !== $this->config->tenant
                        || ($event['installation_ref'] ?? null) !== $this->config->installationRef) {
                        throw new DomainException('invalid_event_scope_or_sequence');
                    }
                    if ($seq <= $applied) {
                        continue;
                    }
                    if ($seq !== $applied + 1) {
                        $gap = true;
                        break;
                    }
                    $this->apply($seller, $tenant, $seq, $event);
                    $applied = $seq;
                    $gap = false;
                }
                $fields = ['applied_seq' => $applied, 'halted_gap' => $gap, 'updated_at' => new DateTimeImmutable];
                if (! $gap && $coverage !== null && $coverage > $row->complete_through_journal_seq) {
                    $fields['complete_through_journal_seq'] = $coverage;
                }
                $cursor->update($fields);

                return [$applied, $gap];
            });
            if (! $gap) {
                break;
            }
        }

        return $after;
    }

    /** A dense event offset is independent of the sparse command journal. */
    private function coverage(array $page, int $after, string $seller): ?int
    {
        $head = $page['journal_seq'] ?? null;
        if (! is_string($head) || (int) $head < $after || (string) (int) $head !== $head
            || ($page['seller_ref'] ?? null) !== $seller
            || ($page['environment'] ?? null) !== $this->config->environment
            || ($page['tenant_id'] ?? null) !== $this->config->tenant
            || ($page['installation_ref'] ?? null) !== $this->config->installationRef
            || ($page['after_seq'] ?? null) !== (string) $after) {
            throw new DomainException('invalid_journal_coverage');
        }
        $complete = array_key_exists('completeThroughJournalSeq', $page);
        foreach ($page['events'] as $event) {
            $position = $event['journal_seq'] ?? null;
            if (! is_string($position) || (int) $position < 1 || (string) (int) $position !== $position
                || (int) $position > (int) $head || ($complete && $position !== (string) ++$after)) {
                throw new DomainException('invalid_journal_coverage');
            }
        }
        if (! $complete) {
            return null;
        }
        $seq = $page['completeThroughJournalSeq'];
        if (! is_string($seq) || (int) $seq < 0 || (string) (int) $seq !== $seq || $head !== (string) $after) {
            throw new DomainException('invalid_journal_coverage');
        }

        return (int) $seq;
    }

    public static function eventId(string $seller, int $seq): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, "urn:edufy:billium:journal:$seller:$seq")->toString();
    }

    private function apply(string $seller, TenantKey $tenant, int $seq, array $event): void
    {
        $type = $event['type'];
        $name = self::ROUTES[$type] ?? throw new DomainException('unsupported_billium_event');
        $payload = $event['payload'];
        $data = [];
        foreach (($payload['receipt'] ?? []) + $payload as $key => $value) {
            $data[Str::snake($key)] = $value;
        }
        $now = new DateTimeImmutable;
        $eventId = self::eventId($seller, $seq);
        $occurredAt = $event['occurred_at'] ?? null;
        if ($type === 'invoice.issued' || $type === 'credit_note.issued') {
            $data = $this->document($seller, $type, $data);
            $issued = $data['issued_at'] ?? $occurredAt ?? $data['placed_at'] ?? null;
            if ($type === 'invoice.issued' && $issued === null) {
                // A receipt without a timestamp must reuse its first publication time on replay.
                $issued = $this->db->table('carrier_outbox')->where('id', $eventId)->value('occurred_at') ?? $now->format(DATE_ATOM);
            }
            $issuedAt = $issued === null ? $now : new DateTimeImmutable($issued);
            if ($type === 'invoice.issued') {
                $occurredAt = $issuedAt;
                $event = self::invoiceEvent($seller, $eventId, $seq, $occurredAt, $data);
            }
            $id = ['seller_ref' => $seller, 'legal_document_ref' => $data['legal_document_ref']];
            $fields = array_intersect_key($data, array_flip(['billing_account_ref', 'economic_ref', 'document_type',
                'status', 'currency', 'total_minor', 'vaulter_file_ref', 'pdf_sha256']));
            self::upsert($this->db, 'bil_document_projections', $id, $fields + [
                'source_seq' => $seq, 'updated_at' => $issuedAt,
            ]);
        } elseif (! self::unboundPayment($event)) {
            $operation = $data['operation_ref'] ?? $data['payment_ref'] ?? throw new DomainException('missing_payment_ref');
            if ($type === 'allocation.applied' || $type === 'allocation.reversed') {
                $data['allocated_minor'] = self::minor($data['allocated_minor'] ?? null);
            }
            if (! isset($data['invoice_ref'], $data['billing_account_ref'], $data['currency'])) {
                $data = $this->paymentScope($seller, $operation, $data);
            }
            $id = ['seller_ref' => $seller, 'operation_ref' => $operation, 'invoice_ref' => $data['invoice_ref']];
            $fields = array_intersect_key($data, array_flip(['billing_account_ref', 'currency', 'captured_minor',
                'refunded_minor', 'allocated_minor', 'observed_state', 'execution_state', 'evidence_ref', 'value_date_utc']));
            if ($type === 'discrepancy.recorded' || ($data['has_open_discrepancy'] ?? false) !== false) {
                $fields['has_open_discrepancy'] = true;
            }
            if ($type === 'payment.outcome') {
                $fields['observed_state'] ??= $data['status'] ?? $data['outcome'] ?? null;
            }
            self::upsert($this->db, 'bil_payment_reconcile_projections', $id, $fields + [
                'source_seq' => $seq, 'updated_at' => $now,
            ]);
        }

        $scope = CarrierScope::columns($tenant);
        $outbox = $this->db->table('carrier_outbox');
        $json = json_encode($event, JSON_THROW_ON_ERROR);
        if (! $outbox->insertOrIgnore($scope + [
            'id' => $eventId, 'name' => $name, 'schema_version' => 1, 'owner_module' => 'billing',
            'actor_type' => 'system', 'payload' => $json, 'occurred_at' => $occurredAt ?? $now,
            'created_at' => $now, 'updated_at' => $now, 'next_attempt_at' => $now,
        ])) {
            $existing = $outbox->where($scope)->where(['id' => $eventId, 'name' => $name, 'owner_module' => 'billing'])->soleValue('payload');
            if (CanonicalDigest::canonicalize($existing) !== CanonicalDigest::canonicalize($json)) {
                throw new DomainException('billium_event_conflict');
            }
        }
    }

    /** Retain the signed evidence in the outbox. Only a later bound event may update an order. */
    private static function unboundPayment(array $event): bool
    {
        $payload = $event['payload'];
        if ($event['type'] !== 'payment.outcome' || (is_string($payload['operationRef'] ?? null) && trim($payload['operationRef']) !== '')
            || ! array_key_exists('externalPaymentRef', $payload)) {
            return false;
        }
        $seq = $event['source_seq'] ?? null;
        $keys = ['sourceAuthority', 'externalPaymentRef', 'payment_journal_seq', 'corroborated', 'fiscal_task_id'];
        if (array_diff(array_keys($payload), $keys) !== []
            || ! is_string($seq) || (int) $seq <= 0 || (string) (int) $seq !== $seq
            || ($payload['payment_journal_seq'] ?? null) !== $seq || ($payload['corroborated'] ?? null) !== false) {
            throw new DomainException('invalid_unbound_payment');
        }
        foreach (['sourceAuthority', 'externalPaymentRef', 'fiscal_task_id'] as $field) {
            if ($field === 'fiscal_task_id' && ! array_key_exists($field, $payload)) {
                continue;
            }
            if (! is_string($payload[$field] ?? null) || trim($payload[$field]) === '') {
                throw new DomainException('invalid_unbound_payment');
            }
        }

        return true;
    }

    private static function invoiceEvent(string $seller, string $id, int $seq, DateTimeImmutable $issued, array $data): array
    {
        $message = [
            'schema' => 'billium.event.v1', 'eventId' => Ulid::fromRfc4122($id)->toBase32(),
            'eventType' => 'invoice.issued.v1', 'sellerRef' => $seller, 'aggregateRef' => $data['invoice_ref'],
            'revision' => $seq, 'occurredAt' => $issued->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'payload' => [
                'invoice_ref' => $data['invoice_ref'], 'billing_account_ref' => $data['billing_account_ref'],
                'total_minor' => $data['total_minor'], 'currency' => $data['currency'],
                'legal_document_ref' => $data['legal_document_ref'],
            ],
        ];
        $message['digest'] = CanonicalDigest::digest($message);

        return $message;
    }

    private function document(string $seller, string $type, array $data): array
    {
        if ($type === 'invoice.issued') {
            if (! is_string($data['invoice_ref'] ?? null) || trim($data['invoice_ref']) === '') {
                throw new DomainException('missing_invoice_ref');
            }
            // A compact issuance receipt only supplies invoiceRef, invoiceNo and status.
            if (! isset($data['legal_document_ref'], $data['billing_account_ref'], $data['currency'], $data['total_minor'])) {
                $data = array_filter($data, static fn ($value) => $value !== null) + $this->replay($seller, 'invoice_ref', $data['invoice_ref']);
            }
        } else {
            $data['legal_document_ref'] ??= $data['credit_note_ref'] ?? null;
            if (isset($data['lines']) && ! isset($data['total_minor'], $data['currency'])) {
                $data['currency'] ??= $data['lines'][0]['money']['currency'] ?? null;
                $total = self::creditNoteTotal($data['lines'], $data['currency']);
                $data['total_minor'] ??= $total;
            }
        }
        $data['document_type'] ??= $type === 'invoice.issued' ? 'invoice' : 'credit_note';
        $data['economic_ref'] ??= $data['invoice_ref'] ?? $data['credit_note_ref'] ?? null;
        $data['total_minor'] = self::minor($data['total_minor'] ?? $data['amount_minor'] ?? null);
        $data['status'] ??= 'issued';
        foreach (['legal_document_ref', 'billing_account_ref', 'economic_ref', 'document_type', 'status', 'currency'] as $field) {
            if (! is_string($data[$field] ?? null) || trim($data[$field]) === '') {
                throw new DomainException('invalid_document_'.$field);
            }
        }

        return $data;
    }

    private static function creditNoteTotal(mixed $lines, mixed $currency): string
    {
        if (! is_array($lines) || ! array_is_list($lines) || $lines === []) {
            throw new DomainException('invalid_credit_note_lines');
        }
        $total = '0';
        foreach ($lines as $line) {
            $money = $line['money'] ?? null;
            if (! isset($money['currency']) || $money['currency'] !== $currency) {
                throw new DomainException('invalid_credit_note_currency');
            }
            $total = bcadd($total, (string) self::minor($money['minor'] ?? null), 0);
        }

        return $total;
    }

    private static function minor(mixed $value): int
    {
        $minor = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($minor === false || $minor < 0) {
            throw new DomainException('invalid_document_minor');
        }

        return $minor;
    }

    private function paymentScope(string $seller, string $operation, array $data): array
    {
        $saga = $this->db->table('commerce.bil_acquisitions')
            ->where(['seller_ref' => $seller, 'payment_ref' => $operation, 'shadow_only' => false,
                'authority_epoch' => $this->config->authorityEpochFor($seller)])->sole();
        $replay = json_decode($saga->replay_payload, true, flags: JSON_THROW_ON_ERROR);
        if ($saga->acquisition_kind === 'refund') {
            $replay = $this->replay($seller, 'payment_ref', $replay['original_payment_ref']);
            if ($saga->invoice_ref !== ($replay['invoice_ref'] ?? null)) {
                throw new DomainException('refund_invoice_mismatch');
            }
        }
        foreach (['invoice_ref', 'billing_account_ref', 'currency'] as $field) {
            $expected = $replay[$field] ?? null;
            if (! is_string($expected) || $expected === '' || ($data[$field] ?? $expected) !== $expected) {
                throw new DomainException('payment_scope_mismatch');
            }
            $data[$field] = $expected;
        }

        return $data;
    }

    private function replay(string $seller, string $column, string $ref): array
    {
        $json = $this->db->table('commerce.bil_acquisitions')
            ->where(['seller_ref' => $seller, $column => $ref, 'shadow_only' => false,
                'authority_epoch' => $this->config->authorityEpochFor($seller)])
            ->where('acquisition_kind', '<>', 'refund')->soleValue('replay_payload');

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Only internal column allowlists reach this statement. Omitted fields survive partial events. */
    private static function upsert(Connection $db, string $table, array $key, array $fields): void
    {
        $row = $key + $fields;
        $columns = implode(', ', array_keys($row));
        $parameters = implode(', ', array_fill(0, count($row), '?'));
        $conflict = implode(', ', array_keys($key));
        $updates = implode(', ', array_map(static fn (string $column) => "$column = EXCLUDED.$column", array_keys($fields)));
        $db->statement("INSERT INTO commerce.$table AS current ($columns) VALUES ($parameters)
            ON CONFLICT ($conflict) DO UPDATE SET $updates WHERE EXCLUDED.source_seq > current.source_seq", array_values($row));
    }
}
