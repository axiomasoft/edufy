<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Infrastructure\BilliumRust\BilliumProjectionConsumer;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\CanonicalDigest;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\RustDocumentListQuery;
use Billing\Infrastructure\BilliumRust\RustPaymentReconcileAdapter;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Opis\JsonSchema\Validator;
use PDO;
use PHPUnit\Framework\TestCase;
use stdClass;

final class PaymentReconcileProjectionFenceTest extends TestCase
{
    private const string SELLER = 'seller:edufy_platform';

    private const array INPUT = [
        'invoice_ref' => 'inv', 'bank_statement_doc_id' => 'statement', 'value_date' => '2026-12-01',
        'currency' => 'RUB', 'payer_inn' => '123', 'amount_minor' => 100, 'mode' => 'bank_transfer_confirm',
    ];

    private SQLiteConnection $db;

    private EdufyBilliumRustConfig $config;

    private object $profile;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec(<<<'SQL'
            PRAGMA foreign_keys = ON;
            ATTACH DATABASE ':memory:' AS commerce;
            CREATE TABLE commerce.bil_projection_cursors (seller_ref TEXT PRIMARY KEY, applied_seq INTEGER DEFAULT 0,
                halted_gap INTEGER DEFAULT 0, updated_at TEXT);
            CREATE TABLE commerce.bil_acquisitions (acquisition_id TEXT, payment_ref TEXT, invoice_ref TEXT,
                seller_ref TEXT, version INTEGER, min_required_seq INTEGER, state TEXT, authority_epoch INTEGER,
                shadow_only INTEGER, acquisition_kind TEXT, replay_payload TEXT, updated_at TEXT);
            CREATE TABLE commerce.bil_payment_reconcile_projections (seller_ref TEXT, operation_ref TEXT,
                invoice_ref TEXT, billing_account_ref TEXT, currency TEXT, observed_state TEXT, execution_state TEXT,
                captured_minor INTEGER DEFAULT 0, refunded_minor INTEGER DEFAULT 0, allocated_minor INTEGER DEFAULT 0,
                evidence_ref TEXT, value_date_utc TEXT, has_open_discrepancy INTEGER DEFAULT 0, source_seq INTEGER,
                updated_at TEXT, PRIMARY KEY(seller_ref, operation_ref, invoice_ref));
            CREATE TABLE commerce.bil_document_projections (seller_ref TEXT, legal_document_ref TEXT,
                billing_account_ref TEXT, economic_ref TEXT, document_type TEXT, status TEXT, currency TEXT,
                total_minor INTEGER, vaulter_file_ref TEXT, pdf_sha256 TEXT, source_seq INTEGER, updated_at TEXT,
                PRIMARY KEY(seller_ref, legal_document_ref));
            CREATE TABLE commerce.bil_document_render_bindings (seller_ref TEXT, legal_document_ref TEXT,
                billing_account_ref TEXT, environment TEXT, document_number TEXT);
            CREATE TABLE carrier_outbox (id TEXT PRIMARY KEY, origin_scope_type TEXT, origin_scope_id TEXT, name TEXT,
                schema_version INTEGER, owner_module TEXT, actor_type TEXT, payload TEXT, occurred_at TEXT,
                created_at TEXT, updated_at TEXT, next_attempt_at TEXT);
            INSERT INTO commerce.bil_projection_cursors VALUES ('seller:edufy_platform', 3, 0, NULL);
            INSERT INTO commerce.bil_acquisitions VALUES ('saga','pay','inv','seller:edufy_platform',1,4,'admitted',1,0,'acquiring','{}',NULL);
            SQL);
        $this->db = new SQLiteConnection($pdo);
        $this->config = new EdufyBilliumRustConfig(engine: 'rust');
        $this->profile = (object) ['inn' => '123', 'billium_account_ref' => 'account'];
    }

    private function event(int $seq, string $type = 'payment.outcome', array $fields = []): array
    {
        return [
            'tenant_id' => 'edufy', 'installation_ref' => 'edufy-prod', 'environment' => 'test',
            'seller_ref' => self::SELLER, 'journal_seq' => (string) $seq, 'type' => $type,
            'payload' => isset($fields['receipt']) ? $fields : $fields + [
                'operation_ref' => 'pay', 'billing_account_ref' => 'account', 'invoice_ref' => 'inv',
                'currency' => 'RUB', 'evidence_ref' => 'statement', 'value_date_utc' => '2026-12-01',
                'observed_state' => 'succeeded', 'allocated_minor' => 100, 'captured_minor' => 100,
            ],
        ];
    }

    private function apply(array ...$events): int
    {
        return (new BilliumProjectionConsumer($this->db, $this->config, static fn () => ['events' => $events]))->consume(self::SELLER);
    }

    private function creditNote(): array
    {
        return BilliumRustPaymentFacade::buildIssueCreditNoteInput([
            'acquisition_id' => 'saga', 'obligation_ref' => 'obligation', 'amount_minor' => 1000,
            'billing_account_ref' => 'account', 'currency' => 'RUB',
        ], 'inv');
    }

    private function documents(?string $cursor = null): Collection
    {
        return (new RustDocumentListQuery)->rows($this->db, self::SELLER, 'account', 'test',
            ['document_types' => ['invoice', 'credit_note'], 'cursor' => $cursor, 'limit' => 1],
            new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-02'));
    }

    private function reconcile(?\Closure $live = null, ?\Closure $between = null): string
    {
        $adapter = new RustPaymentReconcileAdapter($this->db, $this->config, $live ?? static fn () => self::fail('Unexpected HTTP'));
        $request = new stdClass;
        $adapter->prepare($request, self::SELLER, $this->profile, self::INPUT);
        $between?->__invoke();

        return $this->db->transaction(fn () => $adapter->decide($request, self::SELLER, $this->profile, self::INPUT)[0]);
    }

    public function test_missing_row_lag_and_discrepancy_do_not_confirm_or_infer_failure(): void
    {
        self::assertSame('pending_projection', $this->reconcile());
        $this->apply($this->event(4));
        $saga = $this->db->table('commerce.bil_acquisitions');
        $saga->update(['min_required_seq' => 5]);
        self::assertSame('pending_projection', $this->reconcile());
        $this->apply($this->event(5, 'allocation.applied'));
        self::assertSame('succeeded', $this->reconcile());
        $this->apply($this->event(6, 'discrepancy.recorded'), $this->event(7));
        self::assertSame('manual_review', $this->reconcile());
        self::assertSame(1, $this->db->table('commerce.bil_payment_reconcile_projections')->value('has_open_discrepancy'));
    }

    public function test_gap_repulls_from_durable_cursor_without_skipping_or_double_publication(): void
    {
        $offsets = [];
        $consumer = new BilliumProjectionConsumer($this->db, $this->config, function ($seller, $after, $limit) use (&$offsets) {
            self::assertSame([self::SELLER, 100, 0], [$seller, $limit, $this->db->transactionLevel()]);
            $offsets[] = $after;

            return ['events' => [$this->event(5)]];
        });
        self::assertSame(3, $consumer->consume(self::SELLER));
        self::assertSame([3, 3], $offsets);
        $cursor = $this->db->table('commerce.bil_projection_cursors');
        self::assertSame(1, $cursor->value('halted_gap'));
        self::assertSame(0, $this->db->table('carrier_outbox')->count());
        self::assertSame(5, $this->apply($this->event(4), $this->event(5)));
        self::assertSame(0, $cursor->value('halted_gap'));
        $this->apply($this->event(5));
        self::assertSame(2, $this->db->table('carrier_outbox')->count());
    }

    public function test_gap_repair_and_replay_keep_all_five_carrier_routes_unique(): void
    {
        $invoice = ['legal_document_ref' => 'doc', 'economic_ref' => 'inv', 'total_minor' => 100];
        $events = [
            $this->event(4, 'invoice.issued', $invoice),
            $this->event(5, 'credit_note.issued', ['legal_document_ref' => 'note'] + $invoice),
            $this->event(6), $this->event(7, 'allocation.applied'), $this->event(8, 'discrepancy.recorded'),
        ];
        $pages = [[$events[1]], $events];
        $consumer = new BilliumProjectionConsumer($this->db, $this->config, static function () use (&$pages) {
            return ['events' => array_shift($pages)];
        });
        self::assertSame(8, $consumer->consume(self::SELLER));
        $this->db->table('commerce.bil_projection_cursors')->update(['applied_seq' => 3]);
        self::assertSame(8, $this->apply(...$events));
        self::assertEqualsCanonicalizing(['billing.invoice.issued', 'billing.credit_note.issued', 'billing.payment.outcome',
            'billing.allocation.applied', 'billing.discrepancy.recorded'], $this->db->table('carrier_outbox')->pluck('name')->all());
        self::assertSame(8, $this->db->table('commerce.bil_payment_reconcile_projections')->soleValue('source_seq'));
    }

    public function test_live_negative_only_at_tx_zero_and_newer_result_survives_old_journal_event(): void
    {
        $this->apply($this->event(4, fields: ['observed_state' => 'failed']));
        $previous = DB::getFacadeRoot();
        DB::swap($this->db);
        try {
            $http = new Factory;
            $seed = random_bytes(32);
            $public = bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
            $keys = new SignatureKeys('server', bin2hex($seed), 'client', $public, 'request');
            $http->fake(static function ($request) use ($keys) {
                self::assertSame(0, DB::transactionLevel());
                self::assertSame('pay', $request->data()['selector']['paymentRef']);
                $bytes = '{"as_of_seq":"6","seller_ref":"seller:edufy_platform","status":"canceled"}';

                return Factory::response($bytes, 200, ['Content-Type' => 'application/json', SignatureKeys::HEADER => $keys->sign($bytes)]);
            });
            $transport = new SignedTransport($http, $this->config->origin, 'client', bin2hex(random_bytes(32)), 'server',
                $public, $this->config->transportOptions());
            $client = new ExecutionTaskClient($transport);
            $decision = $this->reconcile(static fn (string $seller, string $payment): array => $client->paymentStatusLive($seller, $payment, 1));
            $http->assertSentCount(1);
        } finally {
            DB::swap($previous);
        }
        self::assertSame('failed', $decision);
        self::assertSame('failed', $this->db->table('commerce.bil_acquisitions')->value('state'));
        $this->apply($this->event(5));
        $row = $this->db->table('commerce.bil_payment_reconcile_projections')->sole();
        self::assertSame(['canceled', 6], [$row->observed_state, $row->source_seq]);
    }

    public function test_stale_live_status_nonterminal_and_concurrent_discrepancy_stay_pending(): void
    {
        $this->apply($this->event(4, fields: ['observed_state' => 'failed']));
        foreach ([['failed', 3], ['pending', 5], ['succeeded', 5], ['failed', null]] as [$status, $seq]) {
            self::assertSame('pending_projection', $this->reconcile(static fn () => ['status' => $status, 'as_of_seq' => $seq]));
        }
        self::assertSame('pending_projection', $this->reconcile(static fn () => throw new ConnectionException));
        self::assertSame('pending_projection', $this->reconcile(static fn () => ['status' => 'failed', 'as_of_seq' => 5],
            fn () => $this->db->table('commerce.bil_acquisitions')->increment('version')));
        self::assertSame('manual_review', $this->reconcile(static fn () => ['status' => 'failed', 'as_of_seq' => 5],
            fn () => $this->apply($this->event(5, 'discrepancy.recorded'))));
        self::assertSame('admitted', $this->db->table('commerce.bil_acquisitions')->value('state'));
    }

    public function test_consumer_rolls_back_both_projection_and_outbox_on_invalid_page(): void
    {
        try {
            $this->apply($this->event(4), $this->event(5, 'unrouted'));
            self::fail('Unknown event advanced cursor');
        } catch (DomainException $error) {
            self::assertSame('unsupported_billium_event', $error->getMessage());
        }
        self::assertSame(3, $this->db->table('commerce.bil_projection_cursors')->value('applied_seq'));
        self::assertSame(0, $this->db->table('commerce.bil_payment_reconcile_projections')->count());
        self::assertSame(0, $this->db->table('carrier_outbox')->count());
    }

    public function test_credit_note_receipt_uses_its_own_reference_and_sums_line_money_exactly(): void
    {
        $note = $this->creditNote();
        $note['lines'][] = ['obligationRef' => 'second', 'money' => ['currency' => 'RUB', 'minor' => '9007199254740993']];
        self::assertSame(5, $this->apply($this->event(4, 'credit_note.issued', ['receipt' => $note]), $this->event(5)));
        $row = $this->db->table('commerce.bil_document_projections')->sole();
        self::assertSame(['cn:saga', 'inv', 'account', 'RUB', 9007199254741993, 'issued'],
            [$row->legal_document_ref, $row->economic_ref, $row->billing_account_ref, $row->currency, $row->total_minor, $row->status]);
    }

    public function test_malformed_credit_notes_leave_the_cursor_and_outbox_untouched(): void
    {
        $note = $this->creditNote();
        $mixed = [...$note['lines'], ['money' => ['currency' => 'USD', 'minor' => '1']]];
        foreach ([['lines' => $mixed], ['lines' => []], ['billingAccountRef' => null], ['creditNoteRef' => null],
            ['lines' => [['money' => ['currency' => 'RUB', 'minor' => '1.2']]]]] as $invalid) {
            try {
                $this->apply($this->event(4, 'credit_note.issued', ['receipt' => $invalid + $note]));
                self::fail('Invalid credit note was accepted');
            } catch (DomainException) {
                self::assertSame(3, $this->db->table('commerce.bil_projection_cursors')->soleValue('applied_seq'));
            }
        }
        self::assertSame(0, $this->db->table('commerce.bil_document_projections')->count());
        self::assertSame(0, $this->db->table('carrier_outbox')->count());
    }

    public function test_compact_invoice_receipt_publishes_the_v1_notification_envelope(): void
    {
        $this->db->table('commerce.bil_acquisitions')->update(['replay_payload' => json_encode([
            'legal_document_ref' => 'doc', 'billing_account_ref' => 'account', 'currency' => 'RUB',
            'amount_minor' => '10000', 'tax_minor' => 2000, 'placed_at' => '2026-12-01T10:00:00Z',
        ], JSON_THROW_ON_ERROR)]);
        $receipt = ['invoiceRef' => 'inv', 'invoiceNo' => 'N1', 'status' => 'issued'];
        $event = $this->event(4, 'invoice.issued', ['receipt' => $receipt]);
        $this->apply($event);
        $outbox = $this->db->table('carrier_outbox')->sole();
        self::assertSame(['billing.invoice.issued', 1], [$outbox->name, $outbox->schema_version]);
        $schema = json_decode(file_get_contents(dirname(__DIR__, 5).'/contracts/commerce/events/billing.invoice.issued/v1.schema.json'),
            flags: JSON_THROW_ON_ERROR);
        $message = json_decode($outbox->payload, flags: JSON_THROW_ON_ERROR);
        self::assertTrue((new Validator)->validate($message, $schema->properties->payload)->isValid());
        $asArray = json_decode($outbox->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(CanonicalDigest::digest($asArray), $message->digest);
        self::assertSame('billium.event.v1', $message->schema);
        self::assertSame('invoice.issued.v1', $message->eventType);
        self::assertSame('2026-12-01T10:00:00.000000Z', $message->occurredAt);
        self::assertSame([self::SELLER, 'inv', 4, 'account', 'inv', 'doc', 'RUB', 10000],
            [$message->sellerRef, $message->aggregateRef, $message->revision, $message->payload->billing_account_ref,
                $message->payload->invoice_ref, $message->payload->legal_document_ref, $message->payload->currency, $message->payload->total_minor]);
        $this->db->table('commerce.bil_projection_cursors')->update(['applied_seq' => 3]);
        $this->apply($event);
        self::assertSame($outbox->payload, $this->db->table('carrier_outbox')->soleValue('payload'));
        $this->db->table('commerce.bil_document_render_bindings')->insert(['seller_ref' => self::SELLER,
            'billing_account_ref' => 'account', 'environment' => 'test', 'legal_document_ref' => 'doc', 'document_number' => 'N1']);
        $row = $this->documents()->sole();
        self::assertSame(['N1', 2000, 8000], [$row->legal_number, $row->tax_minor, $row->subtotal_minor]);
    }

    public function test_pre_issuance_rows_are_excluded_before_pagination(): void
    {
        $this->db->table('commerce.bil_document_projections')->insert([
            'seller_ref' => self::SELLER, 'legal_document_ref' => 'draft', 'billing_account_ref' => 'account',
            'economic_ref' => 'inv', 'document_type' => 'invoice', 'status' => 'rendered', 'currency' => 'RUB',
            'total_minor' => 10000, 'source_seq' => 6, 'updated_at' => '2026-12-01 10:00:00',
        ]);
        self::assertCount(0, $this->documents());
    }

    public function test_partial_credit_note_does_not_inherit_invoice_tax(): void
    {
        $this->db->table('commerce.bil_acquisitions')->update(['replay_payload' => '{"tax_minor":2000}']);
        $event = $this->event(4, 'credit_note.issued', ['receipt' => $this->creditNote()]);
        $invoice = $this->event(5, 'invoice.issued', ['legal_document_ref' => 'doc', 'total_minor' => 10000,
            'issued_at' => '2026-12-01T09:00:00Z']);
        $this->apply($event + ['occurred_at' => '2026-12-01T10:00:00Z'], $invoice);
        $rows = $this->documents()->keyBy('document_type');
        self::assertSame(2000, $rows['invoice']->tax_minor);
        $note = $rows['credit_note'];
        self::assertSame([1000, 0, 1000], [$note->total_minor, $note->tax_minor, $note->subtotal_minor]);
    }

    public function test_tax_outside_document_total_cannot_make_subtotal_negative(): void
    {
        $fields = ['issued_at' => '2026-12-01T10:00:00Z', 'total_minor' => 100];
        $this->apply(
            $this->event(4, 'credit_note.issued', ['legal_document_ref' => 'a', 'tax_minor' => -1] + $fields),
            $this->event(5, 'credit_note.issued', ['legal_document_ref' => 'b', 'tax_minor' => 101] + $fields),
        );
        $rows = $this->documents();
        self::assertSame([0, 0], $rows->pluck('tax_minor')->all());
        self::assertSame([100, 100], $rows->pluck('subtotal_minor')->all());
    }

    public function test_document_cursor_and_visibility_use_only_local_projection_and_render_bindings(): void
    {
        $this->db->table('commerce.bil_acquisitions')->update(['replay_payload' => '{"tax_minor":10}']);
        $fields = ['issued_at' => '2026-12-01T10:00:00Z', 'economic_ref' => 'inv', 'legal_number' => 'N1',
            'total_minor' => 100, 'tax_minor' => 10];
        $this->apply($this->event(4, 'invoice.issued', ['legal_document_ref' => 'a'] + $fields),
            $this->event(5, 'credit_note.issued', ['legal_document_ref' => 'b', 'billing_account_ref' => 'other'] + $fields));
        self::assertSame(90, $this->documents()->sole()->subtotal_minor);
        $this->db->table('commerce.bil_document_render_bindings')->insert(['seller_ref' => self::SELLER,
            'billing_account_ref' => 'account', 'environment' => 'test', 'legal_document_ref' => 'b']);
        self::assertSame([5, 4], $this->documents()->pluck('id')->all());
        self::assertSame('a', $this->documents('5')->sole()->legal_document_ref);
    }
}
