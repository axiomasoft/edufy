<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Accredify\JsonCanonicalize\JCS;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutRefundRequest;
use Billing\Infrastructure\BilliumRust\AcquisitionSagaReconciler;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;

final class BilliumRustFacadeSagaTest extends TestCase
{
    public function test_default_billing_engine_remains_php_and_shadow_never_inherits_legacy_outgoing_flag(): void
    {
        $prevEngine = getenv('BILLING_ENGINE');
        $prevRustOut = getenv('BILLIUM_RUST_OUTGOING_ENABLED');
        $prevLegacyOut = getenv('BILLIUM_EXECUTION_OUTGOING_ENABLED');

        try {
            putenv('BILLING_ENGINE');
            putenv('BILLIUM_RUST_OUTGOING_ENABLED');
            putenv('BILLIUM_EXECUTION_OUTGOING_ENABLED=true');

            $defaults = EdufyBilliumRustConfig::defaults();
            self::assertSame(EdufyBilliumRustConfig::ENGINE_PHP, $defaults['engine']);
            self::assertFalse($defaults['outgoing_enabled']);

            // M3: BILLING_ENGINE=rust_shadow + legacy BILLIUM_EXECUTION_OUTGOING_ENABLED=true MUST keep outgoing disabled.
            putenv('BILLING_ENGINE=rust_shadow');
            $shadowDefaults = EdufyBilliumRustConfig::defaults();
            self::assertSame(EdufyBilliumRustConfig::ENGINE_RUST_SHADOW, $shadowDefaults['engine']);
            self::assertFalse($shadowDefaults['outgoing_enabled']);
            self::assertTrue($shadowDefaults['shadow_only']);

            $shadowCfg = EdufyBilliumRustConfig::fromConfig([
                'engine' => 'rust_shadow',
                'outgoing_enabled' => true,
            ]);
            self::assertFalse($shadowCfg->outgoingEnabled);
            self::assertFalse($shadowCfg->canDispatchOutgoingPayments());

            $rustCfg = EdufyBilliumRustConfig::fromConfig([
                'engine' => 'rust',
                'outgoing_enabled' => true,
            ]);
            self::assertTrue($rustCfg->canDispatchOutgoingPayments());
            self::assertFalse($rustCfg->asShadowOnly()->canDispatchOutgoingPayments());
            self::assertTrue($rustCfg->asShadowOnly()->shadowOnly);
        } finally {
            $prevEngine === false ? putenv('BILLING_ENGINE') : putenv('BILLING_ENGINE='.$prevEngine);
            $prevRustOut === false ? putenv('BILLIUM_RUST_OUTGOING_ENABLED') : putenv('BILLIUM_RUST_OUTGOING_ENABLED='.$prevRustOut);
            $prevLegacyOut === false ? putenv('BILLIUM_EXECUTION_OUTGOING_ENABLED') : putenv('BILLIUM_EXECUTION_OUTGOING_ENABLED='.$prevLegacyOut);
        }

        $this->expectException(InvalidArgumentException::class);
        EdufyBilliumRustConfig::fromConfig(['engine' => 'invalid_engine']);
    }

    public function test_steps_0_to_3_commit_saga_and_outbox_before_rust_with_exact_rust_schemas(): void
    {
        $db = $this->createSqliteDb();
        $events = [];
        $capturedInputs = [];
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x31", 32));
        $http = new Factory;

        $http->fake(function ($request) use ($serverPair, $db, &$events, &$capturedInputs) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? '';
            $input = $body['command']['input'] ?? [];
            $events[] = 'rust:'.$op;
            $capturedInputs[$op] = $input;

            if ($op === 'issueInvoiceForObligation') {
                // Verify Step 0 ALREADY committed both bil_acquisitions and carrier_outbox BEFORE first Rust call.
                self::assertSame(0, $db->transactionLevel());
                $sagaRow = $db->table('bil_acquisitions')->where('payment_ref', 'pay-1')->first();
                self::assertNotNull($sagaRow);
                self::assertSame('requested', $sagaRow->state);
                self::assertSame(1, $db->table('carrier_outbox')->where('name', 'billing.acquisition.requested')->count());
            }

            return match ($op) {
                'issueInvoiceForObligation' => $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '11',
                    'receipt' => ['invoiceRef' => 'invoice:pay-1', 'invoiceNo' => '1', 'obligationRef' => 'debt:pay-1', 'status' => 'issued'],
                ]),
                'declareSettlementIntent' => $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '12',
                    'receipt' => ['businessIntentRef' => 'intent:pay-1'],
                ]),
                'dispatchPayment' => $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '15',
                    'task_id' => 'tsk_01',
                    'receipt' => ['task_id' => 'tsk_01', 'execution_id' => $input['execution_id']],
                ]),
                default => self::fail("Unexpected Rust operation {$op}"),
            };
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            defaultSellerRef: 'seller:school:A',
            sellerEpochs: ['seller:school:A' => 4],
        );

        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => ['seller_ref' => 'seller:school:A', 'authority_epoch' => 4, 'billing_account_ref' => 'acc:1'],
            db: $db,
        );

        $status = $facade->initiateAcquiringPayment($this->sampleRequest('pay-1', 'ord-1'));

        self::assertSame('pending', $status->status);
        self::assertSame('pay-1', $status->billiumOperationRef);
        self::assertSame(['rust:issueInvoiceForObligation', 'rust:declareSettlementIntent', 'rust:dispatchPayment'], $events);

        // B1: Verify exact Rust Composite schema (`crates/billium-api/src/adapters/host/receivables.rs:66–115`).
        $composite = $capturedInputs['issueInvoiceForObligation'];
        self::assertSame(['createInvoice', 'issueInvoice', 'recordObligation'], array_keys($composite));
        self::assertSame('acc:1', $composite['recordObligation']['billingAccountRef']);
        self::assertSame('debt:pay-1', $composite['recordObligation']['obligationRef']);
        self::assertSame(['currency' => 'RUB', 'minor' => '150000'], $composite['recordObligation']['money']);
        self::assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', $composite['recordObligation']['termsDigest']);
        self::assertCount(1, $composite['createInvoice']['lines']);
        self::assertSame('debt:pay-1', $composite['createInvoice']['lines'][0]['obligationRef']);
        self::assertSame('25000', $composite['createInvoice']['lines'][0]['taxMinor']);
        self::assertSame('invoice:pay-1', $composite['createInvoice']['invoiceRef']);
        self::assertSame('invoice:pay-1', $composite['issueInvoice']['invoiceRef']);
        self::assertSame(1, $composite['issueInvoice']['expectedRevision']);

        // B1: Verify exact DeclareSettlementIntent schema (`crates/billium-ledger/src/application/settlements.rs:7–18`).
        self::assertSame([
            'billingAccountRef' => 'acc:1',
            'businessIntentRef' => 'intent:pay-1',
            'currency' => 'RUB',
            'obligationRefs' => ['debt:pay-1'],
            'policyVersion' => 'pro_rata_open/1',
        ], $capturedInputs['declareSettlementIntent']);

        // Verify dispatchPayment payload.
        $admit = $capturedInputs['dispatchPayment'];
        self::assertSame('yookassa', $admit['provider']);
        self::assertSame('charge', $admit['operation_kind']);
        self::assertFalse($admit['shadow_only']);

        // Verify persisted saga row.
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-1');
        $row = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertNotNull($row);
        self::assertSame('admitted', $row->state);
        self::assertSame(4, (int) $row->version);
        self::assertSame(15, (int) $row->min_required_seq);
        self::assertSame('invoice:pay-1', $row->invoice_ref);
        self::assertSame(BilliumRustPaymentFacade::executionIdFor($acqId, 'pay-1'), $row->execution_id);
        self::assertSame('acquiring', $row->acquisition_kind);
    }

    public function test_step0_fails_atomically_when_carrier_outbox_is_missing_with_zero_rust_calls(): void
    {
        $db = $this->createSqliteDb(withOutbox: false);
        $rustCalls = 0;
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x35", 32));
        $http = new Factory;
        $http->fake(function () use (&$rustCalls) {
            $rustCalls++;
            self::fail('Rust MUST NOT be called when Step 0 outbox insert fails.');
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST),
            sellerResolver: static fn (): array => ['seller_ref' => 'seller:school:A', 'authority_epoch' => 1, 'billing_account_ref' => 'acc:1'],
            db: $db,
        );

        try {
            $facade->initiateAcquiringPayment($this->sampleRequest('pay-no-outbox', 'ord-no-outbox'));
            self::fail('Expected QueryException when carrier_outbox is missing.');
        } catch (QueryException) {
            // Expected rollback.
        }

        self::assertSame(0, $rustCalls);
        self::assertSame(0, $db->table('bil_acquisitions')->count());
    }

    public function test_timeout_marks_unknown_and_reconciler_replays_byte_identical_canonical_body(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x32", 32));
        $http = new Factory;
        $capturedCommandKeys = [];
        $capturedIntentBodies = [];

        $http->fake(function ($request) use ($serverPair, &$capturedCommandKeys, &$capturedIntentBodies) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $rawBody = $request->body();
            $body = json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? null;
            $query = $body['query'] ?? null;

            if ($op === 'issueInvoiceForObligation') {
                $capturedCommandKeys['invoice'][] = $envelope['command_key'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '21',
                    'receipt' => ['invoiceRef' => 'invoice:pay-timeout', 'journal_seq' => 21],
                ]);
            }
            if ($op === 'declareSettlementIntent') {
                $capturedCommandKeys['intent'][] = $envelope['command_key'];
                $capturedIntentBodies[] = $rawBody;
                if (count($capturedCommandKeys['intent']) === 1) {
                    throw new ConnectionException('Simulated Rust timeout on Step 2');
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '22',
                    'receipt' => ['businessIntentRef' => 'intent:pay-timeout', 'journal_seq' => 22],
                ]);
            }
            if ($op === 'dispatchPayment') {
                $capturedCommandKeys['admit'][] = $envelope['command_key'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '25',
                    'receipt' => ['execution_id' => $body['command']['input']['execution_id'], 'journal_seq' => 25],
                ]);
            }
            if ($query === 'findCommandReceipt') {
                $key = $body['commandKey'];
                $isInvoiceKey = in_array($key, $capturedCommandKeys['invoice'] ?? [], true);

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipt' => $isInvoiceKey ? ['invoiceRef' => 'invoice:pay-timeout', 'journal_seq' => 21] : null,
                ]);
            }
            if ($query === 'listByCausation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipts' => [['invoiceRef' => 'invoice:pay-timeout', 'journal_seq' => 21]],
                ]);
            }

            self::fail('Unexpected request: '.$rawBody);
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            defaultSellerRef: 'seller:school:A',
            sellerEpochs: ['seller:school:A' => 5],
        );

        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => ['seller_ref' => 'seller:school:A', 'authority_epoch' => 5, 'billing_account_ref' => 'acc:5'],
            db: $db,
        );

        $status = $facade->initiateAcquiringPayment($this->sampleRequest('pay-timeout', 'ord-timeout'));
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-timeout');

        $row = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('pending', $status->status);
        self::assertSame('unknown', $row->state);
        self::assertNotSame('failed', $row->state);
        self::assertSame(21, (int) $row->min_required_seq);

        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            db: $db,
        );

        $summary = $reconciler->reconcilePending('seller:school:A');
        self::assertSame(1, $summary['advanced']);
        self::assertSame(0, $summary['still_unknown']);

        $recovered = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('admitted', $recovered->state);
        self::assertSame(25, (int) $recovered->min_required_seq);

        // M1: Step 1 was skipped via findCommandReceipt; Step 2 reused the EXACT command_key AND byte-identical JSON body!
        self::assertCount(1, $capturedCommandKeys['invoice']);
        self::assertCount(2, $capturedCommandKeys['intent']);
        self::assertSame($capturedCommandKeys['intent'][0], $capturedCommandKeys['intent'][1]);
        self::assertSame($capturedIntentBodies[0], $capturedIntentBodies[1]);
        self::assertCount(1, $capturedCommandKeys['admit']);
    }

    public function test_same_payment_reference_across_two_schools_has_zero_contamination(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x33", 32));
        $http = new Factory;
        $seenEnvelopes = [];
        $seq = 100;

        $http->fake(function ($request) use ($serverPair, &$seenEnvelopes, &$seq) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $seenEnvelopes[] = [
                'seller_ref' => $envelope['seller_ref'],
                'authority_epoch' => $envelope['authority_epoch'],
                'path' => $envelope['path'],
                'query' => $body['query'] ?? null,
                'operation' => $body['command']['operation'] ?? null,
            ];

            if (($body['query'] ?? null) === 'findCommandReceipt') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipt' => null,
                ]);
            }
            if (($body['query'] ?? null) === 'listByCausation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipts' => [],
                ]);
            }

            $seq++;

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => (string) $seq,
                'receipt' => [
                    'invoiceRef' => 'inv-'.$envelope['seller_ref'],
                    'execution_id' => $body['command']['input']['execution_id'] ?? null,
                    'journal_seq' => $seq,
                ],
            ]);
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            sellerEpochs: ['seller:school:A' => 7, 'seller:school:B' => 9],
        );

        $activeSchool = 'seller:school:A';
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static function () use (&$activeSchool, $config): array {
                return [
                    'seller_ref' => $activeSchool,
                    'authority_epoch' => $config->authorityEpochFor($activeSchool),
                    'billing_account_ref' => 'acc:'.$activeSchool,
                ];
            },
            db: $db,
        );

        // B2: School A acquires reference 'same'.
        $facade->initiateAcquiringPayment($this->sampleRequest('same', 'ord-a'));

        // B2: School B looks up 'same' -> Rust request MUST be scoped to School B and return null (absent).
        $activeSchool = 'seller:school:B';
        $lookupFromB = $facade->findPaymentByReference('same');
        self::assertNull($lookupFromB);
        $lookupEnvelopes = array_values(array_filter($seenEnvelopes, static fn (array $e): bool => $e['query'] !== null));
        self::assertNotEmpty($lookupEnvelopes);
        foreach ($lookupEnvelopes as $e) {
            self::assertSame('seller:school:B', $e['seller_ref']);
            self::assertSame(9, $e['authority_epoch']);
        }

        // B2: School B acquires the SAME reference 'same' -> distinct row, School A untouched!
        $facade->initiateAcquiringPayment($this->sampleRequest('same', 'ord-b'));

        $acqA = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'same');
        $acqB = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:B', 'same');
        self::assertNotSame($acqA, $acqB);

        $rowA = $db->table('bil_acquisitions')->where('acquisition_id', $acqA)->first();
        $rowB = $db->table('bil_acquisitions')->where('acquisition_id', $acqB)->first();
        self::assertSame('seller:school:A', $rowA->seller_ref);
        self::assertSame('seller:school:B', $rowB->seller_ref);
        self::assertSame(BilliumRustPaymentFacade::executionIdFor($acqA, 'same'), $rowA->execution_id);
        self::assertSame(BilliumRustPaymentFacade::executionIdFor($acqB, 'same'), $rowB->execution_id);
    }

    public function test_concurrent_late_timeout_cannot_overwrite_admitted_state_or_regress_min_required_seq(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x36", 32));
        $http = new Factory;
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-race');

        $http->fake(function ($request) use ($serverPair, $db, $acqId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];

            if ($op === 'issueInvoiceForObligation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '10',
                    'receipt' => ['invoiceRef' => 'invoice:pay-race', 'journal_seq' => 10],
                ]);
            }
            if ($op === 'declareSettlementIntent') {
                // Simulate a competing reconciler advancing the saga to admitted (version=4, min_required_seq=55)
                // while this request is in flight and subsequently times out.
                $db->table('bil_acquisitions')
                    ->where('acquisition_id', $acqId)
                    ->update([
                        'state' => 'admitted',
                        'version' => 4,
                        'min_required_seq' => 55,
                        'execution_id' => 'exec:winner:55',
                    ]);
                throw new ConnectionException('Late timeout after competing admission');
            }

            self::fail("Unexpected op {$op}");
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST),
            sellerResolver: static fn (): array => ['seller_ref' => 'seller:school:A', 'authority_epoch' => 1, 'billing_account_ref' => 'acc:race'],
            db: $db,
        );

        $facade->initiateAcquiringPayment($this->sampleRequest('pay-race', 'ord-race'));

        // M2: Late timeout MUST NOT regress admitted state, version, or min_required_seq!
        $row = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('admitted', $row->state);
        self::assertSame(4, (int) $row->version);
        self::assertSame(55, (int) $row->min_required_seq);
        self::assertSame('exec:winner:55', $row->execution_id);
    }

    public function test_b2b_invoice_reconciliation_never_converts_invoice_into_payment_dispatch(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x37", 32));
        $http = new Factory;
        $calledOps = [];

        $http->fake(function ($request) use ($serverPair, &$calledOps) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? null;
            if ($op !== null) {
                $calledOps[] = $op;
            }
            if ($op === 'issueInvoiceForObligation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '40',
                    'receipt' => ['invoiceRef' => 'invoice:b2b-1', 'journal_seq' => 40],
                ]);
            }

            self::fail('B2B invoice reconciliation MUST NEVER call settlement/dispatch: '.$request->body());
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            sellerEpochs: ['seller:school:A' => 2],
            reconcileStaleAfterSeconds: 1,
        );

        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => ['seller_ref' => 'seller:school:A', 'authority_epoch' => 2, 'billing_account_ref' => 'acc:b2b'],
            db: $db,
        );

        $status = $facade->issueB2bInvoice($this->sampleRequest('b2b-1', 'ord-b2b'));
        self::assertSame('pending', $status->status);

        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'b2b-1');
        // Backdate updated_at far past stale threshold to prove reconciler ignores invoiced B2B rows.
        $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->update([
            'updated_at' => '2020-01-01 00:00:00+00',
        ]);

        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            db: $db,
        );

        // B4: Repeated reconciliation NEVER calls declareSettlementIntent or dispatchPayment.
        $summary1 = $reconciler->reconcilePending('seller:school:A');
        self::assertSame(0, $summary1['advanced']);
        self::assertSame([], $summary1['results']);

        $row = (array) $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        $direct = $reconciler->reconcileOne($row);
        self::assertSame('invoiced', $direct['outcome']);
        self::assertSame(['issueInvoiceForObligation'], $calledOps);
    }

    public function test_find_payment_and_refund_use_supported_routes_and_cover_all_outcomes(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x38", 32));
        $http = new Factory;
        $paths = [];
        $admittedRefundPayload = null;

        $http->fake(function ($request) use ($serverPair, &$paths, &$admittedRefundPayload) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $paths[] = $envelope['path'];
            self::assertStringNotContainsString('/queries', $envelope['path'], 'Unregistered /queries endpoint must never be called.');

            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['command']['operation'] ?? null) === 'dispatchPayment') {
                $admittedRefundPayload = $body['command']['input'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '80',
                    'receipt' => ['execution_id' => $admittedRefundPayload['execution_id'], 'journal_seq' => 80],
                ]);
            }
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipt' => null,
                ]);
            }
            if (($body['query'] ?? null) === 'listByCausation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipts' => [],
                ]);
            }

            self::fail('Unexpected request: '.$request->body());
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            sellerEpochs: ['seller:school:A' => 3],
        );

        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => ['seller_ref' => 'seller:school:A', 'authority_epoch' => 3],
            db: $db,
        );

        // 1. Authoritative absence.
        self::assertNull($facade->findPaymentByReference('absent-ref'));
        self::assertNull($facade->findRefundByReference('absent-refund'));

        // 2. Pending -> requires_action (after confirmation_url persisted) -> captured (after projection barrier).
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-live');
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acqId,
            'seller_ref' => 'seller:school:A',
            'authority_epoch' => 3,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-live',
            'payment_ref' => 'pay-live',
            'state' => 'admitted',
            'version' => 4,
            'min_required_seq' => 50,
            'invoice_ref' => 'invoice:pay-live',
            'execution_id' => 'exec:live',
            'external_payment_ref' => 'yk_live_1',
            'confirmation_url' => null,
            'replay_payload' => json_encode(['currency' => 'RUB', 'amount_minor' => 150000], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        $pending = $facade->findPaymentByReference('pay-live');
        self::assertNotNull($pending);
        self::assertSame('pending', $pending->status);
        self::assertNull($pending->confirmationUrl);

        $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->update([
            'state' => 'dispatched',
            'confirmation_url' => 'https://yookassa.ru/checkout/payments/yk_live_1',
        ]);
        $requiresAction = $facade->findPaymentByReference('pay-live');
        self::assertNotNull($requiresAction);
        self::assertSame('requires_action', $requiresAction->status);
        self::assertSame('https://yookassa.ru/checkout/payments/yk_live_1', $requiresAction->confirmationUrl);

        // Insert projection with cursor BELOW min_required_seq (49 < 50) -> MUST NOT prematurely report captured!
        $db->table('bil_projection_cursors')->insert([
            'seller_ref' => 'seller:school:A',
            'applied_seq' => 49,
            'halted_gap' => 0,
            'updated_at' => '2026-12-14 10:01:00+00',
        ]);
        $db->table('bil_payment_reconcile_projections')->insert([
            'seller_ref' => 'seller:school:A',
            'operation_ref' => 'pay-live',
            'billing_account_ref' => 'acc:1',
            'invoice_ref' => 'invoice:pay-live',
            'currency' => 'RUB',
            'captured_minor' => 150000,
            'refunded_minor' => 0,
            'allocated_minor' => 150000,
            'observed_state' => 'succeeded',
            'execution_state' => 'succeeded',
            'has_open_discrepancy' => 0,
            'source_seq' => 50,
            'updated_at' => '2026-12-14 10:01:00+00',
        ]);
        self::assertSame('requires_action', $facade->findPaymentByReference('pay-live')?->status);

        // Advance cursor to 50 >= min_required_seq -> captured!
        $db->table('bil_projection_cursors')->where('seller_ref', 'seller:school:A')->update(['applied_seq' => 50]);
        $captured = $facade->findPaymentByReference('pay-live');
        self::assertNotNull($captured);
        self::assertSame('captured', $captured->status);
        self::assertSame(150000, $captured->capturedMinor);
        self::assertNull($captured->confirmationUrl);

        // 3. Refund initiation verifies local freeze and NEVER leaks freeze_token into Rust dispatch payload.
        $db->table('trf_grant_freezes')->insert([
            'id' => 'frz_valid_1',
            'space_id' => 'edufy',
            'state' => 'frozen',
            'reason' => 'checkout_refund',
            'evidence_ref' => 'edufy:refund:ref-1',
        ]);
        $refundStatus = $facade->initiateRefund(new CheckoutRefundRequest(
            refundReference: 'ref-1',
            paymentReference: 'pay-live',
            amountMinor: 50000,
            currency: 'RUB',
            reason: 'customer_return',
            freezeToken: 'frz_valid_1',
            requestedAt: new DateTimeImmutable('2026-12-14T11:00:00Z'),
        ));
        self::assertSame('pending', $refundStatus->status);
        self::assertIsArray($admittedRefundPayload);
        self::assertSame('refund', $admittedRefundPayload['operation_kind']);
        self::assertArrayNotHasKey('freeze_token', $admittedRefundPayload);

        self::assertSame('pending', $facade->findRefundByReference('ref-1')?->status);
        $db->table('bil_acquisitions')->where('payment_ref', 'ref-1')->update(['state' => 'succeeded']);
        self::assertSame('succeeded', $facade->findRefundByReference('ref-1')?->status);
    }

    public function test_reconciler_compensates_with_exact_rust_credit_note_schema(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x34", 32));
        $http = new Factory;
        $called = [];

        $http->fake(function ($request) use ($serverPair, &$called) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipt' => ['invoiceRef' => 'invoice:pay-comp', 'journal_seq' => 30],
                ]);
            }
            if (($body['query'] ?? null) === 'listByCausation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipts' => [['invoiceRef' => 'invoice:pay-comp', 'journal_seq' => 30]],
                ]);
            }
            $called[] = ['op' => $body['command']['operation'], 'input' => $body['command']['input']];

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '31',
                'receipt' => ['creditNoteRef' => 'cn-1', 'journal_seq' => 31],
            ]);
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(sellerEpochs: ['seller:school:A' => 2]);
        $updated = [];

        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            updateSaga: static function (string $id, string $seller, int $version, array $fields) use (&$updated): array {
                $updated[$id] = $fields + ['version' => $version + 1];

                return $updated[$id];
            },
        );

        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-comp');
        $result = $reconciler->reconcileOne([
            'acquisition_id' => $acqId,
            'seller_ref' => 'seller:school:A',
            'authority_epoch' => 2,
            'acquisition_kind' => 'acquiring',
            'order_ref' => 'ord-comp',
            'payment_ref' => 'pay-comp',
            'state' => 'unknown',
            'version' => 2,
            'min_required_seq' => 30,
            'replay_payload' => [
                'acquisition_id' => $acqId,
                'billing_account_ref' => 'acc:comp',
                'obligation_ref' => 'debt:pay-comp',
                'invoice_ref' => 'invoice:pay-comp',
                'currency' => 'RUB',
                'amount_minor' => 150000,
            ],
        ], compensate: true);

        self::assertSame('compensated', $result['outcome']);
        self::assertCount(1, $called);
        self::assertSame('issueCreditNote', $called[0]['op']);
        self::assertSame([
            'billingAccountRef' => 'acc:comp',
            'creditNoteRef' => 'cn:'.$acqId,
            'invoiceRef' => 'invoice:pay-comp',
            'legalDocumentRef' => null,
            'lines' => [
                [
                    'money' => ['currency' => 'RUB', 'minor' => '150000'],
                    'obligationRef' => 'debt:pay-comp',
                ],
            ],
            'mode' => 'reverse_allocations',
            'reason' => 'acquisition_saga_compensation',
        ], $called[0]['input']);
        self::assertSame('compensated', $updated[$acqId]['state']);
        self::assertSame(31, $updated[$acqId]['min_required_seq']);
    }

    private function createSqliteDb(bool $withOutbox = true): SQLiteConnection
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(<<<'SQL'
            CREATE TABLE bil_projection_cursors (
                seller_ref TEXT PRIMARY KEY,
                applied_seq INTEGER NOT NULL DEFAULT 0,
                halted_gap INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL
            );
            CREATE TABLE bil_acquisitions (
                acquisition_id TEXT PRIMARY KEY,
                seller_ref TEXT NOT NULL,
                authority_epoch INTEGER NOT NULL,
                acquisition_kind TEXT NOT NULL DEFAULT 'acquiring',
                shadow_only INTEGER NOT NULL DEFAULT 0,
                order_ref TEXT NOT NULL,
                payment_ref TEXT NOT NULL,
                state TEXT NOT NULL,
                version INTEGER NOT NULL DEFAULT 1,
                min_required_seq INTEGER NOT NULL DEFAULT 0,
                invoice_ref TEXT,
                execution_id TEXT,
                external_payment_ref TEXT,
                confirmation_url TEXT,
                replay_payload TEXT NOT NULL DEFAULT '{}',
                created_at TEXT NOT NULL,
                updated_at TEXT NOT NULL,
                UNIQUE (seller_ref, payment_ref)
            );
            CREATE TABLE bil_payment_reconcile_projections (
                seller_ref TEXT NOT NULL,
                operation_ref TEXT NOT NULL,
                billing_account_ref TEXT NOT NULL,
                invoice_ref TEXT NOT NULL,
                currency TEXT NOT NULL,
                captured_minor INTEGER NOT NULL DEFAULT 0,
                refunded_minor INTEGER NOT NULL DEFAULT 0,
                allocated_minor INTEGER NOT NULL DEFAULT 0,
                observed_state TEXT,
                execution_state TEXT,
                evidence_ref TEXT,
                value_date_utc TEXT,
                has_open_discrepancy INTEGER NOT NULL DEFAULT 0,
                source_seq INTEGER NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (seller_ref, operation_ref, invoice_ref)
            );
            CREATE TABLE trf_grant_freezes (
                id TEXT PRIMARY KEY,
                space_id TEXT,
                state TEXT NOT NULL,
                reason TEXT NOT NULL,
                evidence_ref TEXT NOT NULL
            );
            SQL);
        if ($withOutbox) {
            $pdo->exec(<<<'SQL'
                CREATE TABLE carrier_outbox (
                    id TEXT PRIMARY KEY,
                    name TEXT NOT NULL,
                    schema_version INTEGER NOT NULL,
                    owner_module TEXT NOT NULL,
                    actor_type TEXT NOT NULL,
                    actor_id TEXT,
                    origin_scope_type TEXT,
                    origin_scope_id TEXT,
                    payload TEXT NOT NULL,
                    occurred_at TEXT NOT NULL,
                    status TEXT NOT NULL,
                    attempts INTEGER NOT NULL,
                    next_attempt_at TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                );
                SQL);
        }

        return new SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);
    }

    private function sampleRequest(string $paymentRef, string $orderRef): CheckoutPaymentRequest
    {
        return new CheckoutPaymentRequest(
            paymentReference: $paymentRef,
            orderRef: $orderRef,
            orderNumber: 'ORD-001',
            amountMinor: 150000,
            currency: 'RUB',
            customerRef: 'school:11111111-1111-4111-8111-111111111111',
            placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
            customerEmail: 'billing@school.test',
            taxMinor: 25000,
            lines: [
                [
                    'id' => 'line-1',
                    'component' => 'subscription.base',
                    'name' => 'School Portal Plan',
                    'quantity' => 1,
                    'total' => 150000,
                    'tax' => 25000,
                ],
            ],
        );
    }

    private function makeTransport(Factory $http, string $serverPair): SignedTransport
    {
        return new SignedTransport(
            $http,
            'http://127.0.0.1:8080',
            'host',
            str_repeat('0b', 32),
            'server',
            bin2hex(sodium_crypto_sign_publickey($serverPair)),
            [
                'tenant' => 'edufy',
                'installation_ref' => 'edufy-test',
                'environment' => 'test',
            ],
        );
    }

    /** @param array<string, mixed> $payload */
    private function signedJson(string $serverPair, array $payload, int $status = 200, string $contentType = 'application/json'): \GuzzleHttp\Promise\PromiseInterface
    {
        $canonical = (new JCS)->canonicalizeValue($payload);
        $sig = sodium_crypto_sign_detached($canonical, sodium_crypto_sign_secretkey($serverPair));

        return Factory::response($canonical, $status, [
            'Content-Type' => $contentType,
            SignatureKeys::HEADER => 'ed25519;kid=server;sig='.sodium_bin2base64($sig, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
        ]);
    }
}
