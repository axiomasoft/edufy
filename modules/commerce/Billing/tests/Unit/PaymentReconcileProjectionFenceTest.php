<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Infrastructure\BilliumRust\BilliumProjectionConsumer;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\CanonicalDigest;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\RustDocumentListQuery;
use Billing\Infrastructure\BilliumRust\RustPaymentReconcileAdapter;
use Billing\Tests\Support\BilliumProjectionFixture;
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
        $this->db = BilliumProjectionFixture::database();
        $this->db->getPdo()->exec(<<<'SQL'
            INSERT INTO commerce.bil_projection_cursors VALUES ('seller:edufy_platform', 3, 0, NULL, 0);
            INSERT INTO commerce.bil_acquisitions VALUES ('saga','pay','inv','seller:edufy_platform',1,4,'admitted',1,0,'acquiring','{}',NULL);
            SQL);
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
        return (new BilliumProjectionConsumer($this->db, $this->config, function ($seller, $after) use ($events) {
            $head = $after + count($events);
            if (($events[0]['journal_seq'] ?? null) !== (string) ($after + 1)) {
                return $this->partialPage($after, $events);
            }

            return $this->page($after, (string) $head, $events);
        }))->consume(self::SELLER);
    }

    private function page(int $after, string $coverage, array $events = []): array
    {
        return [
            'tenant_id' => 'edufy', 'installation_ref' => 'edufy-prod', 'environment' => 'test',
            'seller_ref' => self::SELLER, 'after_seq' => (string) $after, 'events' => $events,
            'journal_seq' => (string) ($after + count($events)), 'completeThroughJournalSeq' => $coverage,
        ];
    }

    private function partialPage(int $after, array $events): array
    {
        $page = $this->page($after, '0', $events);
        unset($page['completeThroughJournalSeq']);
        $page['journal_seq'] = '100';

        return $page;
    }

    public function test_partial_page_must_match_the_requested_scope_offset_and_event_head(): void
    {
        $page = $this->partialPage(3, [$this->event(4)]);
        foreach ([
            ['tenant_id' => 'foreign'], ['installation_ref' => 'old'], ['seller_ref' => 'other'],
            ['environment' => 'live'], ['after_seq' => '2'], ['after_seq' => 3],
            ['journal_seq' => '3'], ['journal_seq' => '9223372036854775808'], ['journal_seq' => '04'],
        ] as $invalid) {
            try {
                (new BilliumProjectionConsumer($this->db, $this->config, static fn () => $invalid + $page))->consume(self::SELLER);
                self::fail('Invalid partial page advanced projection');
            } catch (DomainException $error) {
                self::assertSame('invalid_journal_coverage', $error->getMessage());
            }
        }
        $cursor = $this->db->table('commerce.bil_projection_cursors')->sole();
        self::assertSame([3, 0], [$cursor->applied_seq, $cursor->complete_through_journal_seq]);
        self::assertSame(0, $this->db->table('carrier_outbox')->count());
        self::assertSame(0, $this->db->table('commerce.bil_payment_reconcile_projections')->count());
    }

    public function test_only_complete_scoped_pages_advance_the_command_barrier_even_when_no_event_is_new(): void
    {
        $page = $this->page(3, '90', [$this->event(4)]);
        unset($page['completeThroughJournalSeq']);
        $consume = fn (array $page) => (new BilliumProjectionConsumer($this->db, $this->config,
            static fn () => $page))->consume(self::SELLER);
        self::assertSame(4, $consume($page));
        self::assertSame('pending_projection', $this->reconcile());
        $this->db->table('commerce.bil_acquisitions')->update(['min_required_seq' => 90]);
        $cursor = $this->db->table('commerce.bil_projection_cursors');
        foreach ([
            ['seller_ref' => 'elsewhere'], ['tenant_id' => 'foreign'], ['installation_ref' => 'old'],
            ['environment' => 'prod'], ['after_seq' => '3'], ['journal_seq' => '5'],
            ['completeThroughJournalSeq' => 90], ['completeThroughJournalSeq' => '090'],
            ['completeThroughJournalSeq' => '9223372036854775808'], ['completeThroughJournalSeq' => '-1'],
            ['events' => [$this->event(6)], 'journal_seq' => '5'],
        ] as $invalid) {
            try {
                $consume($invalid + $this->page(4, '90'));
                self::fail('Unproven command coverage');
            } catch (DomainException $error) {
                self::assertSame('invalid_journal_coverage', $error->getMessage());
            }
        }
        self::assertSame(0, $cursor->value('complete_through_journal_seq'));
        self::assertSame(4, $consume($this->page(4, '90')));
        self::assertSame('succeeded', $this->reconcile());
        self::assertSame(4, $consume($this->page(4, '23')));
        self::assertSame(90, $cursor->value('complete_through_journal_seq'));
        $stale = new BilliumProjectionConsumer($this->db, $this->config, function () use ($consume) {
            $consume($this->page(4, '93', [$this->event(5)]));

            return $this->page(4, '99');
        });
        self::assertSame(5, $stale->consume(self::SELLER));
        self::assertSame(93, $cursor->value('complete_through_journal_seq'));
    }

    public function test_external_evidence_is_relayed_without_guessing_an_order_or_blocking_the_bound_outcome(): void
    {
        $event = $this->event(4) + ['source_seq' => '15'];
        $event['payload'] = [
            'sourceAuthority' => 'bank', 'externalPaymentRef' => 'bank-id', 'payment_journal_seq' => '15', 'corroborated' => false,
        ];
        $payments = $this->db->table('commerce.bil_payment_reconcile_projections');
        $outbox = $this->db->table('carrier_outbox');
        $apply = fn (array $row) => (new BilliumProjectionConsumer($this->db, $this->config,
            fn ($seller, $after) => $this->page($after, '18', [$row])))->consume(self::SELLER);
        foreach ([
            ['sourceAuthority' => ''], ['externalPaymentRef' => null], ['payment_journal_seq' => '14'],
            ['payment_journal_seq' => 15], ['corroborated' => true], ['fiscal_task_id' => null],
            ['operationRef' => null], ['payment_ref' => 'pay'], ['executionState' => 'captured'],
            ['money' => ['currency' => 'RUB', 'minor' => '100']], ['capturedMinor' => '100'], ['unknown' => true],
        ] as $invalid) {
            try {
                $apply(['payload' => $invalid + $event['payload']] + $event);
                self::fail('Unexpected raw payment shape');
            } catch (DomainException $error) {
                self::assertSame('invalid_unbound_payment', $error->getMessage());
                self::assertSame(3, $this->db->table('commerce.bil_projection_cursors')->soleValue('applied_seq'));
            }
        }
        self::assertSame(0, $outbox->count());
        $event['payload']['fiscal_task_id'] = 'task';
        self::assertSame(4, $apply($event));
        self::assertSame(0, $payments->count());
        self::assertSame($event, json_decode($outbox->soleValue('payload'), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('pending_projection', $this->reconcile());
        $bound = $this->event(5);
        unset($bound['payload']['operation_ref']);
        $bound['payload'] += ['operationRef' => 'pay', 'externalPaymentRef' => 'bank-id'];
        self::assertSame(5, $apply($bound));
        self::assertSame('pay', $payments->soleValue('operation_ref'));
        self::assertSame('succeeded', $this->reconcile());
        self::assertSame(2, $outbox->count());
    }

    public function test_unbound_refund_uses_its_own_operation_and_the_original_invoice_scope(): void
    {
        $sagas = $this->db->table('commerce.bil_acquisitions');
        $sagas->update(['replay_payload' => json_encode([
            'invoice_ref' => 'inv', 'billing_account_ref' => 'account', 'currency' => 'RUB',
        ], JSON_THROW_ON_ERROR)]);
        $sagas->insert([
            'seller_ref' => self::SELLER, 'authority_epoch' => 1, 'shadow_only' => false, 'payment_ref' => 'refund',
            'acquisition_kind' => 'refund', 'invoice_ref' => 'inv', 'replay_payload' => '{"original_payment_ref":"pay"}',
        ]);
        $event = $this->event(4);
        $event['payload'] = ['operationRef' => 'refund', 'executionState' => 'succeeded', 'currency' => 'RUB'];
        $this->apply($event);
        $row = $this->db->table('commerce.bil_payment_reconcile_projections')->sole();
        self::assertSame(['refund', 'inv', 'account', 'succeeded'],
            [$row->operation_ref, $row->invoice_ref, $row->billing_account_ref, $row->execution_state]);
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

            return $this->partialPage($after, [$this->event(5)]);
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

    public function test_allocation_receipts_update_one_payment_and_replay_without_duplicate_events(): void
    {
        $scope = ['operationRef' => 'pay', 'invoiceRef' => 'inv', 'billingAccountRef' => 'account', 'currency' => 'RUB'];
        $applied = $this->event(5, 'allocation.applied', ['receipt' => $scope + [
            'allocationRef' => 'entry', 'source' => ['operationRef' => 'provider-id'], 'allocatedMinor' => '100',
        ]]);
        $reversed = $this->event(6, 'allocation.reversed', ['receipt' => $scope + [
            'originalEntryRef' => 'entry', 'remainder' => null, 'allocatedMinor' => '0',
        ]]);
        $this->apply($this->event(4, fields: ['allocated_minor' => 0]), $applied);
        $payments = $this->db->table('commerce.bil_payment_reconcile_projections');
        self::assertSame(100, $payments->soleValue('allocated_minor'));
        self::assertSame(6, $this->apply($reversed));
        self::assertSame(6, $this->apply($applied, $reversed));
        self::assertSame(0, $payments->soleValue('allocated_minor'));
        self::assertSame(100, $payments->soleValue('captured_minor'));
        self::assertSame('pay', $payments->soleValue('operation_ref'));
        self::assertSame(['billing.payment.outcome', 'billing.allocation.applied', 'billing.allocation.reversed'],
            $this->db->table('carrier_outbox')->pluck('name')->all());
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
        $consumer = new BilliumProjectionConsumer($this->db, $this->config, function ($seller, $after) use (&$pages) {
            return $this->partialPage($after, array_shift($pages));
        });
        self::assertSame(8, $consumer->consume(self::SELLER));
        $this->db->table('commerce.bil_projection_cursors')->update(['applied_seq' => 3]);
        self::assertSame(8, $this->apply(...$events));
        self::assertEqualsCanonicalizing(['billing.invoice.issued', 'billing.credit_note.issued', 'billing.payment.outcome',
            'billing.allocation.applied', 'billing.discrepancy.recorded'], $this->db->table('carrier_outbox')->pluck('name')->all());
        self::assertSame(8, $this->db->table('commerce.bil_payment_reconcile_projections')->soleValue('source_seq'));
    }

    public function test_live_negative_only_at_tx_zero_fences_saga_without_writing_a_command_as_event_position(): void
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
                $bytes = '{"journal_seq":"64","paymentRef":"pay","seller_ref":"seller:edufy_platform","status":"canceled"}';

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
        self::assertSame(5, $row->source_seq);
        self::assertSame(64, $this->db->table('commerce.bil_acquisitions')->value('min_required_seq'));
        self::assertSame('pending_projection', $this->reconcile());
    }

    public function test_stale_live_status_nonterminal_and_concurrent_discrepancy_stay_pending(): void
    {
        $this->apply($this->event(4, fields: ['observed_state' => 'failed']));
        $identity = ['seller_ref' => self::SELLER, 'paymentRef' => 'pay'];
        self::assertSame('pending_projection', $this->reconcile(static fn () => $identity + ['journal_seq' => '54', 'corroborated' => true]));
        foreach ([['failed', 3], ['pending', 5], ['succeeded', 5], ['failed', null]] as [$status, $seq]) {
            self::assertSame('pending_projection', $this->reconcile(static fn () => $identity + ['status' => $status, 'journal_seq' => $seq]));
        }
        self::assertSame('pending_projection', $this->reconcile(static fn () => throw new ConnectionException));
        self::assertSame('pending_projection', $this->reconcile(static fn () => $identity + ['status' => 'failed', 'journal_seq' => 5],
            fn () => $this->db->table('commerce.bil_acquisitions')->increment('version')));
        self::assertSame('manual_review', $this->reconcile(static fn () => $identity + ['status' => 'failed', 'journal_seq' => 5],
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
        self::assertSame(0, $this->db->table('commerce.bil_projection_cursors')->value('complete_through_journal_seq'));
    }

    public function test_bad_allocation_balance_cannot_advance_either_cursor(): void
    {
        foreach (['allocation.applied', 'allocation.reversed'] as $type) {
            foreach ([null, '-1', '1.23'] as $amount) {
                try {
                    $this->apply($this->event(4), $this->event(5, $type, ['allocated_minor' => $amount]));
                    self::fail('Invalid allocation amount was accepted');
                } catch (DomainException) {
                    $cursor = $this->db->table('commerce.bil_projection_cursors')->sole();
                    self::assertSame([3, 0], [$cursor->applied_seq, $cursor->complete_through_journal_seq]);
                }
            }
        }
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
