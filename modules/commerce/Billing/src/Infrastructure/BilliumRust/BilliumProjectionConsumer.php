<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billium\Contracts\Contracts\Codec;
use Closure;
use DateTimeImmutable;
use DomainException;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\CarrierScope;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;
use Ramsey\Uuid\Uuid;

final readonly class BilliumProjectionConsumer
{
    private const array ROUTES = [
        'invoice.issued' => 'billing.invoice.issued',
        'credit_note.issued' => 'billing.credit_note.issued',
        'payment.outcome' => 'billing.payment.outcome',
        'allocation.applied' => 'billing.allocation.applied',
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
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $page = ($this->pull)($seller, $after, 100);
            $events = $page['events'] ?? throw new DomainException('invalid_event_page');
            if (!is_array($events) || !array_is_list($events) || count($events) > 100) {
                throw new DomainException('invalid_event_page');
            }
            [$after, $gap] = $this->db->transaction(function () use ($key, $seller, $events, $tenant): array {
                $cursor = $this->db->table('commerce.bil_projection_cursors')->where($key);
                $row = $cursor->lockForUpdate()->sole();
                $applied = (int) $row->applied_seq;
                $gap = (bool) $row->halted_gap;
                foreach ($events as $event) {
                    $position = $event['journal_seq'] ?? null;
                    $seq = is_string($position) || is_int($position) ? filter_var($position, FILTER_VALIDATE_INT) : false;
                    if (!$seq || $seq < 1 || ($event['seller_ref'] ?? null) !== $seller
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
                $cursor->update(['applied_seq' => $applied, 'halted_gap' => $gap, 'updated_at' => new DateTimeImmutable]);

                return [$applied, $gap];
            });
            if (!$gap) {
                break;
            }
        }

        return $after;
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
        if ($type === 'invoice.issued' || $type === 'credit_note.issued') {
            $data = $this->document($seller, $type, $data);
            $issued = $data['issued_at'] ?? $event['occurred_at'] ?? $data['placed_at'] ?? 'now';
            $id = ['seller_ref' => $seller, 'legal_document_ref' => $data['legal_document_ref']];
            $fields = array_intersect_key($data, array_flip(['billing_account_ref', 'economic_ref', 'document_type',
                'status', 'currency', 'total_minor', 'vaulter_file_ref', 'pdf_sha256']));
            self::upsert($this->db, 'bil_document_projections', $id, $fields + [
                'source_seq' => $seq, 'updated_at' => new DateTimeImmutable($issued),
            ]);
        } else {
            $operation = $data['operation_ref'] ?? $data['payment_ref'] ?? throw new DomainException('missing_payment_ref');
            if (!isset($data['invoice_ref'], $data['billing_account_ref'], $data['currency'])) {
                $data += $this->replay($seller, 'payment_ref', $operation);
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

        $id = self::eventId($seller, $seq);
        $scope = CarrierScope::columns($tenant);
        $outbox = $this->db->table('carrier_outbox');
        $json = json_encode($event, JSON_THROW_ON_ERROR);
        if (!$outbox->insertOrIgnore($scope + [
            'id' => $id, 'name' => $name, 'schema_version' => 1, 'owner_module' => 'billing',
            'actor_type' => 'system', 'payload' => $json, 'occurred_at' => $event['occurred_at'] ?? $now,
            'created_at' => $now, 'updated_at' => $now, 'next_attempt_at' => $now,
        ])) {
            $existing = $outbox->where($scope)->where(['id' => $id, 'name' => $name, 'owner_module' => 'billing'])->soleValue('payload');
            $codec = Codec::forRevision('2027-01');
            if ($codec->canonicalize($existing) !== $codec->canonicalize($json)) {
                throw new DomainException('billium_event_conflict');
            }
        }
    }

    private function document(string $seller, string $type, array $data): array
    {
        // A compact issuance receipt only supplies invoiceRef, invoiceNo and status.
        if ($type === 'invoice.issued' && !isset($data['legal_document_ref'], $data['billing_account_ref'], $data['currency'], $data['total_minor'])) {
            $data += $this->replay($seller, 'invoice_ref', $data['invoice_ref']);
        }
        $data['document_type'] ??= $type === 'invoice.issued' ? 'invoice' : 'credit_note';
        $data['economic_ref'] ??= $data['invoice_ref'] ?? $data['credit_note_ref'];
        $data['total_minor'] ??= $data['amount_minor'];
        $data['status'] ??= 'issued';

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
