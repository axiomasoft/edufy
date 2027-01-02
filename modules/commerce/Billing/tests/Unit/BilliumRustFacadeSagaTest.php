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
use Billium\Laravel\ProblemException;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use Closure;
use DateTimeImmutable;
use DomainException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\Ref as TarifflerRef;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ScopeRequired;

final class BilliumRustFacadeSagaTest extends TestCase
{
    public function test_default_billing_engine_is_rust_with_outgoing_disabled_and_shadow_locks_outgoing_off(): void
    {
        $prevEngine = getenv('BILLING_ENGINE');
        $prevRustOut = getenv('BILLIUM_RUST_OUTGOING_ENABLED');
        $prevLegacyOut = getenv('BILLIUM_EXECUTION_OUTGOING_ENABLED');

        try {
            putenv('BILLING_ENGINE');
            putenv('BILLIUM_RUST_OUTGOING_ENABLED');
            putenv('BILLIUM_EXECUTION_OUTGOING_ENABLED=true');

            $defaults = EdufyBilliumRustConfig::defaults();
            self::assertSame(EdufyBilliumRustConfig::ENGINE_RUST, $defaults['engine']);
            self::assertFalse($defaults['outgoing_enabled']);

            $shadowCfg = EdufyBilliumRustConfig::fromConfig([
                'engine' => 'rust',
                'shadow_only' => true,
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
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:A',
                'authority_epoch' => 4,
                'billing_account_ref' => 'acc:1',
                'seller_snapshot' => ['legalName' => 'OOO School A', 'taxId' => '7701234567', 'taxRegime' => 'osno'],
            ],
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
        self::assertSame('27049', $composite['createInvoice']['lines'][0]['taxMinor']);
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
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:A',
                'authority_epoch' => 1,
                'billing_account_ref' => 'acc:1',
                'seller_snapshot' => ['legalName' => 'OOO School A', 'taxId' => '7701234567', 'taxRegime' => 'osno'],
            ],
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
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:A',
                'authority_epoch' => 5,
                'billing_account_ref' => 'acc:5',
                'seller_snapshot' => ['legalName' => 'OOO School A', 'taxId' => '7701234567', 'taxRegime' => 'osno'],
            ],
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
                    'seller_snapshot' => ['legalName' => 'OOO '.$activeSchool, 'taxId' => '7701234567', 'taxRegime' => 'osno'],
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
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:A',
                'authority_epoch' => 1,
                'billing_account_ref' => 'acc:race',
                'seller_snapshot' => ['legalName' => 'OOO School A', 'taxId' => '7701234567', 'taxRegime' => 'osno'],
            ],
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
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:A',
                'authority_epoch' => 2,
                'billing_account_ref' => 'acc:b2b',
                'seller_snapshot' => ['legalName' => 'OOO School A', 'taxId' => '7701234567', 'taxRegime' => 'osno'],
            ],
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

        // 3. Refund initiation verifies canonical Tariffler JSONB freeze and NEVER leaks freeze_token into Rust dispatch payload.
        $db->table('trf_grant_freezes')->insert([
            'id' => 'frz_valid_1',
            'space_id' => 'edufy',
            'state' => 'frozen',
            'reason' => 'checkout_refund',
            'evidence_ref' => (new TarifflerRef('edufy', 'refund', 'ref-1'))->key(),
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
        self::assertArrayNotHasKey('tariffler_space_id', $admittedRefundPayload);

        // Local replay_payload retains freeze_token for worker revalidation (B4).
        $refundRow = $db->table('bil_acquisitions')->where('payment_ref', 'ref-1')->first();
        $refundReplay = BilliumRustPaymentFacade::decodeReplayPayload($refundRow->replay_payload);
        self::assertSame('frz_valid_1', $refundReplay['freeze_token']);

        self::assertSame('pending', $facade->findRefundByReference('ref-1')?->status);
        // Without verified provider outcome or valid projection, succeeded state alone does NOT bypass barrier (B5/M7).
        $db->table('bil_acquisitions')->where('payment_ref', 'ref-1')->update(['state' => 'succeeded']);
        self::assertSame('pending', $facade->findRefundByReference('ref-1')?->status);

        // Once verified provider outcome is persisted and cursor meets min_required_seq -> succeeded.
        $refundReplay['verified_dispatch'] = [
            'external_payment_ref' => 'yk_ref_1',
            'verified_amount_minor' => 50000,
            'verified_currency' => 'RUB',
        ];
        $db->table('bil_acquisitions')->where('payment_ref', 'ref-1')->update([
            'replay_payload' => json_encode($refundReplay, JSON_THROW_ON_ERROR),
        ]);
        $db->table('bil_projection_cursors')->where('seller_ref', 'seller:school:A')->update(['applied_seq' => 60]);
        self::assertSame('pending', $facade->findRefundByReference('ref-1')?->status);
        $db->table('bil_projection_cursors')->where('seller_ref', 'seller:school:A')->update(['applied_seq' => 80]);
        self::assertSame('succeeded', $facade->findRefundByReference('ref-1')?->status);
    }

    public function test_native_reversal_recovers_by_command_key_after_a_lost_reply(): void
    {
        $seller = 'seller:school:A';
        $id = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-reverse');
        $key = BilliumRustPaymentFacade::commandKey($id, BilliumRustPaymentFacade::STEP_COMPENSATE_REVERSE_ALLOCATION);
        $saga = [
            'acquisition_id' => $id,
            'seller_ref' => $seller,
            'authority_epoch' => 2,
            'payment_ref' => 'pay-reverse',
            'state' => 'unknown',
            'version' => 1,
            'replay_payload' => ['acquisition_id' => $id, 'billing_account_ref' => 'acc:reverse'],
        ];
        $allocation = [
            'commandClass' => 'allocate',
            'causationRef' => $id,
            'opaqueDigest' => 'sha256:'.str_repeat('a', 64),
            'journal_seq' => '40',
            'result' => ['receipt' => ['allocationRef' => 'alc:entry']],
        ];
        $committed = null;
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x31", 32));
        $http = new Factory;
        $http->fake(function ($request) use ($serverPair, $seller, $id, $key, $allocation, &$committed) {
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $reply = ['seller_ref' => $seller];
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                $reply['receipt'] = $body['commandKey'] === $key ? $committed : null;

                return $this->signedJson($serverPair, $reply);
            }
            if (($body['query'] ?? null) === 'listByCausation') {
                self::assertSame($id, $body['causationRef']);
                $reply['receipts'] = $committed === null ? [$allocation] : [$allocation, $committed];

                return $this->signedJson($serverPair, $reply);
            }
            self::assertNull($committed, 'A committed reversal must not be sent twice');
            self::assertSame($key, $body['commandKey']);
            self::assertSame('reverseAllocation', $body['command']['operation']);
            self::assertSame([
                'billingAccountRef' => 'acc:reverse',
                'cause' => 'acquisition_saga_compensation',
                'originalEntryRef' => 'alc:entry',
                'remainder' => null,
                'reversalRef' => 'rev:'.$id,
            ], $body['command']['input']);
            $committed = [
                'commandClass' => 'reverseAllocation',
                'commandKey' => $key,
                'journal_seq' => '41',
                'result' => ['receipt' => $body['command']['input']],
            ];
            throw new ConnectionException('Lost reversal response');
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(sellerEpochs: [$seller => 2]),
            updateSaga: static function (string $id, string $seller, int $version, array $fields) use (&$saga): array {
                $saga = $fields + ['version' => $version + 1] + $saga;

                return $saga;
            },
        );

        self::assertSame('unknown', $reconciler->reconcileOne($saga, compensate: true)['outcome']);
        self::assertNotNull($committed);
        $recovered = $reconciler->reconcileOne($saga);
        self::assertSame('compensated', $recovered['outcome']);
        self::assertSame(['reverseAllocation:recovered'], $recovered['actions']);
        self::assertSame(41, $recovered['min_required_seq']);
    }

    public function test_reconciler_compensates_with_exact_rust_credit_note_schema(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x34", 32));
        $http = new Factory;
        $called = [];

        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-comp');
        $invoiceKey = BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_INVOICE);

        $http->fake(function ($request) use ($serverPair, &$called, $invoiceKey) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipt' => ($body['commandKey'] ?? null) === $invoiceKey
                        ? ['invoiceRef' => 'invoice:pay-comp', 'journal_seq' => 30]
                        : null,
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

    public function test_b1_deterministic_step2_rejection_compensates_or_fails_instead_of_spinning_in_unknown(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x35", 32));
        $http = new Factory;
        $ops = [];

        $http->fake(function ($request) use ($serverPair, &$ops) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? $body['query'] ?? 'unknown';
            $ops[] = $op;

            if ($op === 'issueInvoiceForObligation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '11',
                    'receipt' => ['invoiceRef' => 'invoice:pay-rej', 'invoiceNo' => '1', 'status' => 'issued'],
                ]);
            }

            // Deterministic 403 operation_denied (e.g. unsupported declareSettlementIntent / issueCreditNote).
            return $this->signedJson(
                $serverPair,
                [
                    'code' => 'operation_denied',
                    'title' => 'Operation denied',
                    'detail' => "Operation {$op} is not supported on this endpoint",
                    'status' => 403,
                    'retryable' => false,
                    'sameKey' => false,
                ],
                status: 403,
                contentType: 'application/problem+json',
            );
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(sellerEpochs: ['seller:school:A' => 1]);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:A',
                'authority_epoch' => 1,
                'billing_account_ref' => 'acc:school:A',
                'seller_snapshot' => ['legalName' => 'OOO School A', 'taxId' => '7701234567', 'taxRegime' => 'osno'],
            ],
            db: $db,
        );

        try {
            $facade->initiateAcquiringPayment($this->sampleRequest('pay-rej', 'ord-rej'));
            self::fail('Expected ProblemException on deterministic 403 operation_denied.');
        } catch (ProblemException $e) {
            self::assertSame(403, $e->status);
            self::assertSame('operation_denied', $e->problemCode);
        }

        // B1: Attempted compensation (`issueCreditNote`); when that also returned 403, transitioned to `failed` (NOT `unknown`!)
        // AND retained recoverable `compensation_evidence` in replay_payload!
        self::assertSame(['issueInvoiceForObligation', 'declareSettlementIntent', 'issueCreditNote'], $ops);
        $row = $db->table('bil_acquisitions')->where('payment_ref', 'pay-rej')->first();
        self::assertSame('failed', $row->state);
        self::assertSame(11, (int) $row->min_required_seq);
        self::assertNull($row->execution_id);
        $rejReplay = BilliumRustPaymentFacade::decodeReplayPayload($row->replay_payload);
        self::assertSame('rejected_requires_compensation', $rejReplay['compensation_evidence']['status'] ?? null);
        self::assertTrue($rejReplay['compensation_evidence']['requires_compensation'] ?? false);
        self::assertSame('operation_denied', $rejReplay['compensation_evidence']['rejection_code'] ?? null);

        // Reconciler MUST NOT select `failed` rows or resubmit unsupported commands infinitely.
        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            db: $db,
        );
        $beforeCount = count($ops);
        $summary = $reconciler->reconcilePending('seller:school:A');
        self::assertSame(0, $summary['still_unknown']);
        self::assertCount($beforeCount, $ops);
    }

    public function test_b2_production_tenant_runtime_rejects_missing_context_and_isolates_central_and_schools(): void
    {
        $db = $this->createSqliteDb();
        $this->seedBillingProfile($db, '11111111-1111-4111-8111-111111111111', 'school', 'acct:school:11111111-1111-4111-8111-111111111111');
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x36", 32));
        $http = new Factory;
        $seenSellers = [];

        $http->fake(function ($request) use ($serverPair, &$seenSellers) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $seenSellers[] = $envelope['seller_ref'];
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'receipt' => null]);
            }

            return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'receipts' => []]);
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(
            sellerEpochs: [
                'seller:edufy_platform' => 1,
                'seller:school:11111111-1111-4111-8111-111111111111' => 2,
                'seller:school:22222222-2222-4222-8222-222222222222' => 3,
            ],
        );
        self::assertSame('seller:edufy_platform', $config->defaultSellerRef);

        // 1. Null TenantRuntime MUST throw ScopeRequired (NEVER fall back to seller:platform:central!).
        $facadeNoTenant = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            tenant: null,
            db: $db,
        );
        try {
            $facadeNoTenant->findPaymentByReference('pay-missing-ctx');
            self::fail('Expected ScopeRequired when TenantRuntime is null.');
        } catch (ScopeRequired) {
            self::assertSame([], $seenSellers);
        }

        // 2. TenantRuntime with ContextState::missing() MUST throw ScopeRequired!
        $runtime = $this->makeTenantRuntime(ContextState::missing());
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            tenant: $runtime,
            db: $db,
        );
        try {
            $facade->findPaymentByReference('pay-missing-state');
            self::fail('Expected ScopeRequired when TenantRuntime state is missing.');
        } catch (ScopeRequired) {
            self::assertSame([], $seenSellers);
        }

        // 3. Explicit central frame -> resolves to default authenticated central seller (`seller:edufy_platform`).
        $runtime->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('billing:test'), function () use ($facade): void {
            self::assertNull($facade->findPaymentByReference('pay-central'));
        });
        self::assertContains('seller:edufy_platform', $seenSellers);

        // 4. Consecutive active school frames -> isolated sellers with zero leakage!
        $seenSellers = [];
        $schoolA = '11111111-1111-4111-8111-111111111111';
        $schoolB = '22222222-2222-4222-8222-222222222222';
        $runtime->run(Selection::tenant(new IsolationIdentity('school', $schoolA), new ProfileRef('laravel-scoped', 1)), new Purpose('billing:test'), function () use ($facade): void {
            self::assertNull($facade->findPaymentByReference('pay-shared'));
        });
        $runtime->run(Selection::tenant(new IsolationIdentity('school', $schoolB), new ProfileRef('laravel-scoped', 1)), new Purpose('billing:test'), function () use ($facade): void {
            self::assertNull($facade->findPaymentByReference('pay-shared'));
        });
        self::assertSame([
            'seller:school:'.$schoolA,
            'seller:school:'.$schoolA,
            'seller:school:'.$schoolA,
            'seller:school:'.$schoolB,
            'seller:school:'.$schoolB,
            'seller:school:'.$schoolB,
        ], $seenSellers);
    }

    public function test_m1_terminal_compensated_retry_and_cas_loss_stop_all_subsequent_rust_commands(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x37", 32));
        $http = new Factory;
        $calledOps = [];

        $http->fake(function ($request) use ($serverPair, &$calledOps, $db) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];
            $calledOps[] = $op;

            if ($op === 'issueInvoiceForObligation' && str_contains($request->body(), 'pay-cas-race')) {
                // Simulate concurrent writer compensating the saga while Step 1 is in flight!
                $db->table('bil_acquisitions')
                    ->where('payment_ref', 'pay-cas-race')
                    ->update(['state' => 'compensated', 'version' => 2]);
            }

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '21',
                'receipt' => ['invoiceRef' => 'invoice:pay-cas-race', 'status' => 'issued'],
            ]);
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(sellerEpochs: ['seller:school:A' => 1]);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:A',
                'authority_epoch' => 1,
                'billing_account_ref' => 'acc:school:A',
                'seller_snapshot' => ['legalName' => 'OOO School A', 'taxId' => '7701234567', 'taxRegime' => 'osno'],
            ],
            db: $db,
        );

        // 1. Existing compensated acquisition MUST short-circuit BEFORE any Rust network call!
        $compId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-already-comp');
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $compId,
            'seller_ref' => 'seller:school:A',
            'authority_epoch' => 1,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-comp',
            'payment_ref' => 'pay-already-comp',
            'state' => 'compensated',
            'version' => 5,
            'min_required_seq' => 20,
            'replay_payload' => json_encode([
                'amount_minor' => 150000,
                'tax_minor' => 27049,
                'currency' => 'RUB',
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $compStatus = $facade->initiateAcquiringPayment($this->sampleRequest('pay-already-comp', 'ord-comp'));
        self::assertSame('cancelled', $compStatus->status);
        self::assertSame([], $calledOps);

        // 2. Duplicate reference with mutated amount_minor MUST be rejected!
        try {
            $facade->initiateAcquiringPayment(new CheckoutPaymentRequest(
                paymentReference: 'pay-already-comp',
                orderRef: 'ord-comp',
                orderNumber: 'ORD-001',
                amountMinor: 122000,
                currency: 'RUB',
                customerRef: 'school:11111111-1111-4111-8111-111111111111',
                placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                customerEmail: 'billing@school.test',
                taxMinor: 22000,
                lines: [['id' => 'l1', 'component' => 'sub', 'name' => 'Plan', 'quantity' => 1, 'total' => 122000, 'tax' => 22000]],
            ));
            self::fail('Expected DomainException on mutated duplicate amount_minor.');
        } catch (DomainException $e) {
            self::assertStringContainsString('amount_minor mismatch', $e->getMessage());
        }

        // 3. CAS loss after Step 1 MUST stop immediately without issuing Step 2 or Step 3!
        $raceStatus = $facade->initiateAcquiringPayment($this->sampleRequest('pay-cas-race', 'ord-cas-race'));
        self::assertSame('cancelled', $raceStatus->status);
        self::assertSame(['issueInvoiceForObligation'], $calledOps);
    }

    public function test_m2_refund_recovery_restores_execution_id_from_replay_when_rust_receipt_omits_it(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x38", 32));
        $http = new Factory;

        $http->fake(function ($request) use ($serverPair) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('findCommandReceipt', $body['query']);

            // Real Rust dispatchPayment receipt contains task_id + journal_seq (NO execution_id field!).
            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'receipt' => ['task_id' => 'tsk_019c1234', 'journal_seq' => '61'],
            ]);
        })->preventStrayRequests();

        $seller = 'seller:school:A';
        $refRef = 'ref:pay:019c1234-5678-7abc-8def-0123456789ab';
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, $refRef);
        $expectedExecId = BilliumRustPaymentFacade::refundExecutionIdFor($acqId, $refRef);

        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acqId,
            'seller_ref' => $seller,
            'authority_epoch' => 2,
            'acquisition_kind' => BilliumRustPaymentFacade::KIND_REFUND,
            'shadow_only' => 0,
            'order_ref' => 'ord-ref-rec',
            'payment_ref' => $refRef,
            'state' => 'unknown',
            'version' => 2,
            'min_required_seq' => 0,
            'execution_id' => null,
            'replay_payload' => json_encode([
                'acquisition_id' => $acqId,
                'acquisition_kind' => 'refund',
                'payment_ref' => $refRef,
                'original_payment_ref' => 'pay:019c1234-5678-7abc-8def-0123456789ab',
                'execution_id' => $expectedExecId,
                'provider' => 'yookassa',
                'amount_minor' => 50000,
                'currency' => 'RUB',
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        $transport = $this->makeTransport($http, $serverPair);
        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(sellerEpochs: [$seller => 2]),
            db: $db,
        );

        $summary = $reconciler->reconcilePending($seller);
        self::assertSame(1, $summary['advanced']);
        $row = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('admitted', $row->state);
        self::assertSame($expectedExecId, $row->execution_id);
        self::assertSame(61, (int) $row->min_required_seq);
    }

    public function test_m3_execution_ids_for_real_commerz_uuidv7_references_fit_yookassa_64_char_limit(): void
    {
        $seller = 'seller:school:11111111-1111-4111-8111-111111111111';
        $refs = [
            'ordinary' => 'pay:019c1234-5678-7abc-8def-0123456789ab',
            'grouped' => 'pay:grp:019c1234-5678-7abc-8def-0123456789ab',
            'refund' => 'ref:pay:019c1234-5678-7abc-8def-0123456789ab',
        ];

        $generated = [];
        foreach ($refs as $kind => $ref) {
            $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, $ref);
            $execId = $kind === 'refund'
                ? BilliumRustPaymentFacade::refundExecutionIdFor($acqId, $ref)
                : BilliumRustPaymentFacade::executionIdFor($acqId, $ref);
            self::assertLessThanOrEqual(64, strlen($execId), "{$kind} execution_id exceeded 64 chars: {$execId}");
            self::assertMatchesRegularExpression('/\A[!-~]{1,64}\z/', $execId);
            $generated[$kind] = $execId;
        }
        self::assertCount(3, array_unique($generated));

        // Seller isolation: identical payment reference for another seller yields a distinct execution_id.
        $otherAcqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:22222222-2222-4222-8222-222222222222', $refs['ordinary']);
        self::assertNotSame($generated['ordinary'], BilliumRustPaymentFacade::executionIdFor($otherAcqId, $refs['ordinary']));
    }

    public function test_m4_facade_resolves_canonical_billing_profile_and_snapshots_from_db(): void
    {
        $db = $this->createSqliteDb();
        $schoolUuid = '11111111-1111-4111-8111-111111111111';
        $this->seedBillingProfile($db, $schoolUuid, 'school', 'billing_account:'.$schoolUuid);

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x39", 32));
        $http = new Factory;
        $capturedInvoiceInput = null;
        $http->fake(function ($request) use ($serverPair, &$capturedInvoiceInput) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if ($body['command']['operation'] === 'issueInvoiceForObligation') {
                $capturedInvoiceInput = $body['command']['input'];
            }

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '71',
                'receipt' => ['invoiceRef' => 'invoice:pay-prof', 'invoiceNo' => '71', 'status' => 'issued'],
            ]);
        })->preventStrayRequests();

        $runtime = $this->makeTenantRuntime(ContextState::missing());
        $transport = $this->makeTransport($http, $serverPair);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(sellerEpochs: ['seller:school:'.$schoolUuid => 2]),
            tenant: $runtime,
            db: $db,
        );

        $runtime->run(
            Selection::tenant(new IsolationIdentity('school', $schoolUuid), new ProfileRef('laravel-scoped', 1)),
            new Purpose('billing:test'),
            fn () => $facade->issueB2bInvoice($this->sampleRequest('pay-prof', 'ord-prof')),
        );

        self::assertIsArray($capturedInvoiceInput);
        self::assertSame('billing_account:'.$schoolUuid, $capturedInvoiceInput['recordObligation']['billingAccountRef']);
        self::assertSame('OOO School Alpha', $capturedInvoiceInput['createInvoice']['snapshot']['buyerSnapshot']['legalName']);
        self::assertSame('7701234567', $capturedInvoiceInput['createInvoice']['snapshot']['buyerSnapshot']['taxId']);
        self::assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', $capturedInvoiceInput['createInvoice']['snapshot']['approvedSnapshotDigest']);
    }

    public function test_b5_and_m7_negative_projection_and_authority_barriers_block_false_positive_confirmation(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x3a", 32));
        $http = new Factory;
        $http->fake(function ($request) use ($serverPair) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'receipt' => null]);
            }

            return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'receipts' => []]);
        })->preventStrayRequests();

        $seller = 'seller:school:A';
        $transport = $this->makeTransport($http, $serverPair);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                sellerEpochs: [$seller => 5],
            ),
            sellerResolver: static fn (): array => ['seller_ref' => $seller, 'authority_epoch' => 5],
            db: $db,
        );

        // Case 1: Combined M7 probe — saga=succeeded, min_required_seq=55, cursor.applied_seq=20, halted_gap=true,
        // projection.has_open_discrepancy=true, projection.captured_minor=77 -> MUST NOT return captured or 77!
        $acq1 = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-barrier-1');
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acq1,
            'seller_ref' => $seller,
            'authority_epoch' => 5,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-b1',
            'payment_ref' => 'pay-barrier-1',
            'state' => 'succeeded',
            'version' => 4,
            'min_required_seq' => 55,
            'invoice_ref' => 'invoice:pay-barrier-1',
            'replay_payload' => json_encode(['currency' => 'RUB', 'amount_minor' => 150000], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $db->table('bil_projection_cursors')->insert([
            'seller_ref' => $seller,
            'applied_seq' => 20,
            'halted_gap' => 1,
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $db->table('bil_payment_reconcile_projections')->insert([
            'seller_ref' => $seller,
            'operation_ref' => 'pay-barrier-1',
            'billing_account_ref' => 'acc:1',
            'invoice_ref' => 'invoice:pay-barrier-1',
            'currency' => 'RUB',
            'captured_minor' => 77,
            'refunded_minor' => 0,
            'allocated_minor' => 77,
            'observed_state' => 'succeeded',
            'execution_state' => 'succeeded',
            'has_open_discrepancy' => 1,
            'source_seq' => 20,
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $res1 = $facade->findPaymentByReference('pay-barrier-1');
        self::assertSame('pending', $res1?->status);
        self::assertNull($res1?->capturedMinor);

        // Case 2: Unhalted cursor with sufficient seq, but has_open_discrepancy=1 -> MUST NOT return captured!
        $db->table('bil_projection_cursors')->where('seller_ref', $seller)->update(['applied_seq' => 60, 'halted_gap' => 0]);
        $res2 = $facade->findPaymentByReference('pay-barrier-1');
        self::assertSame('pending', $res2?->status);
        self::assertNull($res2?->capturedMinor);

        // Case 3: No discrepancy, sufficient seq, but halted_gap=1 -> MUST NOT return captured!
        $db->table('bil_payment_reconcile_projections')->where('operation_ref', 'pay-barrier-1')->update(['has_open_discrepancy' => 0]);
        $db->table('bil_projection_cursors')->where('seller_ref', $seller)->update(['halted_gap' => 1]);
        $res3 = $facade->findPaymentByReference('pay-barrier-1');
        self::assertSame('pending', $res3?->status);
        self::assertNull($res3?->capturedMinor);

        // Case 4: Unhalted cursor, no discrepancy, BUT saga.state='succeeded' with NO verified_dispatch and NO projection ->
        // MUST NOT fabricate capturedMinor from requested replay_payload.amount_minor (B5)!
        $db->table('bil_projection_cursors')->where('seller_ref', $seller)->update(['halted_gap' => 0, 'applied_seq' => 60]);
        $acq4 = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-unverified');
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acq4,
            'seller_ref' => $seller,
            'authority_epoch' => 5,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-b4',
            'payment_ref' => 'pay-unverified',
            'state' => 'succeeded',
            'version' => 4,
            'min_required_seq' => 55,
            'replay_payload' => json_encode(['currency' => 'RUB', 'amount_minor' => 150000], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $res4 = $facade->findPaymentByReference('pay-unverified');
        self::assertSame('pending', $res4?->status);
        self::assertNull($res4?->capturedMinor);

        // Case 5: Stale authority_epoch (saga.authority_epoch = 4 != current 5) -> MUST NOT return captured!
        $acq5 = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-stale-epoch');
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acq5,
            'seller_ref' => $seller,
            'authority_epoch' => 4,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-b5',
            'payment_ref' => 'pay-stale-epoch',
            'state' => 'succeeded',
            'version' => 4,
            'min_required_seq' => 55,
            'replay_payload' => json_encode([
                'currency' => 'RUB',
                'amount_minor' => 150000,
                'verified_dispatch' => ['verified_amount_minor' => 150000],
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $res5 = $facade->findPaymentByReference('pay-stale-epoch');
        self::assertSame('pending', $res5?->status);
        self::assertNull($res5?->capturedMinor);

        // Case 6: Shadow-originated row (shadow_only=1) under live engine -> MUST NOT leak into live lookup (returns null)!
        $acq6 = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-shadow-row');
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acq6,
            'seller_ref' => $seller,
            'authority_epoch' => 5,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 1,
            'order_ref' => 'ord-b6',
            'payment_ref' => 'pay-shadow-row',
            'state' => 'succeeded',
            'version' => 4,
            'min_required_seq' => 55,
            'replay_payload' => json_encode([
                'currency' => 'RUB',
                'amount_minor' => 150000,
                'verified_dispatch' => ['verified_amount_minor' => 150000],
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        self::assertNull($facade->findPaymentByReference('pay-shadow-row'));
    }

    public function test_b3_lost_credit_note_response_never_admits_payment_and_recovers_to_compensated(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x3b", 32));
        $seller = 'seller:school:A';
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-lost-cn');
        $invoiceKey = BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_INVOICE);
        $creditNoteKey = BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_COMPENSATE_CREDIT_NOTE);

        $committedReceipts = [];
        $initialOps = [];
        $recoveryOps = [];
        $phase = 'initial';

        $http = new Factory;
        $http->fake(function ($request) use ($serverPair, &$committedReceipts, &$initialOps, &$recoveryOps, &$phase, $invoiceKey, $creditNoteKey) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? null;
            $query = $body['query'] ?? null;

            if ($op !== null) {
                if ($phase === 'initial') {
                    $initialOps[] = $op;
                } else {
                    $recoveryOps[] = $op;
                }
            }

            if ($op === 'issueInvoiceForObligation') {
                $receipt = ['invoiceRef' => 'invoice:pay-lost-cn', 'journal_seq' => 41, 'operation' => 'issueInvoiceForObligation'];
                $committedReceipts[$invoiceKey] = $receipt;

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '41',
                    'receipt' => $receipt,
                ]);
            }
            if ($op === 'declareSettlementIntent') {
                return $this->signedJson(
                    $serverPair,
                    [
                        'code' => 'business_rule_rejected',
                        'title' => 'Settlement rejected',
                        'detail' => 'Rejected',
                        'status' => 422,
                        'retryable' => false,
                        'sameKey' => false,
                    ],
                    status: 422,
                    contentType: 'application/problem+json',
                );
            }
            if ($op === 'issueCreditNote') {
                // Credit note commits remotely in Rust, then response is lost on the wire!
                $committedReceipts[$creditNoteKey] = [
                    'operation' => 'issueCreditNote',
                    'creditNoteRef' => 'cn:'.$envelope['causation_ref'],
                    'invoiceRef' => 'invoice:pay-lost-cn',
                    'journal_seq' => 42,
                ];
                throw new ConnectionException('Simulated lost credit-note response');
            }
            if ($op === 'dispatchPayment') {
                self::fail('B3 VIOLATION: dispatchPayment MUST NEVER be submitted after credit note!');
            }
            if ($query === 'findCommandReceipt') {
                $key = (string) ($body['commandKey'] ?? '');

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipt' => $committedReceipts[$key] ?? null,
                ]);
            }
            if ($query === 'listByCausation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipts' => array_values($committedReceipts),
                ]);
            }

            self::fail('Unexpected request: '.$request->body());
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST, sellerEpochs: [$seller => 2]);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => [
                'seller_ref' => $seller,
                'authority_epoch' => 2,
                'billing_account_ref' => 'acc:lost-cn',
                'seller_snapshot' => ['legalName' => 'OOO School A', 'taxId' => '7701234567', 'taxRegime' => 'osno'],
            ],
            db: $db,
        );

        try {
            $facade->initiateAcquiringPayment($this->sampleRequest('pay-lost-cn', 'ord-lost-cn'));
            self::fail('Expected ProblemException on deterministic 422 rejection.');
        } catch (ProblemException $e) {
            self::assertSame(422, $e->status);
        }

        self::assertSame(['issueInvoiceForObligation', 'declareSettlementIntent', 'issueCreditNote'], $initialOps);
        $afterInitial = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('unknown', $afterInitial->state);
        $replayAfter = BilliumRustPaymentFacade::decodeReplayPayload($afterInitial->replay_payload);
        self::assertIsArray($replayAfter['compensation_intent'] ?? null);
        self::assertSame($creditNoteKey, $replayAfter['compensation_intent']['command_keys']['credit_note'] ?? null);

        // Now run ordinary forward-default reconciliation (`reconcilePending`, compensate=false).
        $phase = 'recovery';
        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            db: $db,
        );
        $summary = $reconciler->reconcilePending($seller);
        self::assertSame(0, $summary['advanced']);
        self::assertSame(1, $summary['compensated']);
        self::assertSame([], $recoveryOps, 'Already-committed remote credit note must recover with zero forward or duplicate commands');

        $final = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('compensated', $final->state);
        self::assertNull($final->execution_id);
        self::assertSame(42, (int) $final->min_required_seq);
    }

    public function test_m1_competing_compensation_during_reconciliation_prevents_dispatch_payment(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x3c", 32));
        $seller = 'seller:school:A';
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-rec-race');
        $invoiceKey = BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_INVOICE);

        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acqId,
            'seller_ref' => $seller,
            'authority_epoch' => 3,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-rec-race',
            'payment_ref' => 'pay-rec-race',
            'state' => 'unknown',
            'version' => 2,
            'min_required_seq' => 30,
            'invoice_ref' => 'invoice:pay-rec-race',
            'replay_payload' => json_encode([
                'acquisition_id' => $acqId,
                'acquisition_kind' => 'acquiring',
                'seller_ref' => $seller,
                'authority_epoch' => 3,
                'billing_account_ref' => 'acc:rec-race',
                'customer_ref' => 'school:11111111-1111-4111-8111-111111111111',
                'order_ref' => 'ord-rec-race',
                'payment_ref' => 'pay-rec-race',
                'obligation_ref' => 'debt:pay-rec-race',
                'invoice_ref' => 'invoice:pay-rec-race',
                'intent_ref' => 'intent:pay-rec-race',
                'execution_id' => BilliumRustPaymentFacade::executionIdFor($acqId, 'pay-rec-race'),
                'provider' => 'yookassa',
                'component_ref' => 'subscription.base',
                'currency' => 'RUB',
                'amount_minor' => 150000,
                'tax_minor' => 27049,
                'terms_digest' => 'sha256:'.hash('sha256', 'terms:pay-rec-race'),
                'shadow_only' => false,
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        $calledOps = [];
        $http = new Factory;
        $http->fake(function ($request) use ($serverPair, $db, $acqId, $invoiceKey, &$calledOps) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? null;
            $query = $body['query'] ?? null;

            if ($query === 'findCommandReceipt') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipt' => ($body['commandKey'] ?? null) === $invoiceKey
                        ? ['invoiceRef' => 'invoice:pay-rec-race', 'journal_seq' => 30]
                        : null,
                ]);
            }
            if ($query === 'listByCausation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipts' => [['invoiceRef' => 'invoice:pay-rec-race', 'journal_seq' => 30]],
                ]);
            }

            $calledOps[] = $op;
            if ($op === 'declareSettlementIntent') {
                // Simulate a competing writer winning with `compensated` while Step 2 is in flight!
                $db->table('bil_acquisitions')
                    ->where('acquisition_id', $acqId)
                    ->update([
                        'state' => 'compensated',
                        'version' => 9,
                        'min_required_seq' => 45,
                    ]);

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '31',
                    'receipt' => ['businessIntentRef' => 'intent:pay-rec-race', 'journal_seq' => 31],
                ]);
            }
            if ($op === 'dispatchPayment') {
                self::fail('M1 VIOLATION: dispatchPayment MUST NOT execute after competing compensated transition!');
            }

            self::fail('Unexpected request: '.$request->body());
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(sellerEpochs: [$seller => 3]),
            db: $db,
        );

        $row = (array) $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        $result = $reconciler->reconcileOne($row);

        self::assertSame('compensated', $result['outcome']);
        self::assertSame(['declareSettlementIntent'], $calledOps);
        $after = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('compensated', $after->state);
        self::assertSame(9, (int) $after->version);
        self::assertNull($after->execution_id);
    }

    public function test_m2_central_b2b_invoice_persists_platform_seller_snapshot_and_school_custody_scope(): void
    {
        $db = $this->createSqliteDb();
        $platformUuid = '99999999-9999-4999-8999-999999999999';
        $schoolUuid = '11111111-1111-4111-8111-111111111111';
        $this->seedBillingProfile($db, $platformUuid, 'platform_seller', 'acct:platform_seller:'.$platformUuid, 'osno', 'OOO Edufy Platform', '7709998887');
        $this->seedBillingProfile($db, $schoolUuid, 'school', 'billing_account:'.$schoolUuid, 'osno', 'MBOU School #42', '7701234567');

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x3d", 32));
        $http = new Factory;
        $capturedInput = null;
        $http->fake(function ($request) use ($serverPair, &$capturedInput) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $capturedInput = $body['command']['input'];

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '75',
                'receipt' => ['invoiceRef' => 'invoice:b2b-central-1', 'invoiceNo' => '75', 'status' => 'issued'],
            ]);
        })->preventStrayRequests();

        $runtime = $this->makeTenantRuntime(ContextState::missing());
        $transport = $this->makeTransport($http, $serverPair);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                sellerEpochs: ['seller:edufy_platform' => 1],
            ),
            tenant: $runtime,
            db: $db,
        );

        $runtime->run(
            Selection::central(new ProfileRef('laravel-scoped', 1)),
            new Purpose('billing:test'),
            fn () => $facade->issueB2bInvoice($this->sampleRequest('b2b-central-1', 'ord-b2b-central')),
        );

        self::assertIsArray($capturedInput);
        $snap = $capturedInput['createInvoice']['snapshot'];
        self::assertSame('OOO Edufy Platform', $snap['sellerSnapshot']['legalName'] ?? null);
        self::assertSame('7709998887', $snap['sellerSnapshot']['taxId'] ?? null);
        self::assertSame('school', $snap['termsSnapshot']['scopeType'] ?? null);
        self::assertSame($schoolUuid, $snap['termsSnapshot']['scopeId'] ?? null);
        self::assertSame($schoolUuid, $snap['termsSnapshot']['school_scope_id'] ?? null);
    }

    public function test_m3_authoritative_tax_snapshots_match_russian_tax_calculator_and_reject_mismatches(): void
    {
        $db = $this->createSqliteDb();
        $schoolOsno = '11111111-1111-4111-8111-111111111111';
        $schoolUsn = '22222222-2222-4222-8222-222222222222';
        $schoolNpd = '33333333-3333-4333-8333-333333333333';
        $this->seedBillingProfile($db, $schoolOsno, 'school', 'billing_account:'.$schoolOsno, 'osno');
        $this->seedBillingProfile($db, $schoolUsn, 'school', 'billing_account:'.$schoolUsn, 'usn_6');
        $this->seedBillingProfile($db, $schoolNpd, 'school', 'billing_account:'.$schoolNpd, 'npd');

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x3e", 32));
        $capturedSnapshots = [];
        $http = new Factory;
        $http->fake(function ($request) use ($serverPair, &$capturedSnapshots) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['command']['operation'] ?? null) === 'issueInvoiceForObligation') {
                $capturedSnapshots[$body['command']['input']['createInvoice']['invoiceRef']] = $body['command']['input']['createInvoice']['snapshot']['taxSnapshot'];
            }

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '80',
                'receipt' => ['invoiceRef' => $body['command']['input']['createInvoice']['invoiceRef'] ?? 'inv', 'status' => 'issued'],
            ]);
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST);

        // 1. Standard Dec 2026 service line (net=10000, tax=2200, gross=12200) -> MUST freeze RU_VAT_22 & ru-tax-2026!
        $facadeOsno = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:'.$schoolOsno,
                'authority_epoch' => 1,
                'billing_account_ref' => 'billing_account:'.$schoolOsno,
            ],
            db: $db,
        );
        $facadeOsno->issueB2bInvoice(new CheckoutPaymentRequest(
            paymentReference: 'pay-tax-2026',
            orderRef: 'ord-tax-2026',
            orderNumber: 'ORD-T1',
            amountMinor: 12200,
            currency: 'RUB',
            customerRef: 'school:'.$schoolOsno,
            placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
            customerEmail: 'b@school.test',
            taxMinor: 2200,
            lines: [['id' => 'l1', 'component' => 'subscription.base', 'name' => 'Service', 'quantity' => 1, 'total' => 12200, 'tax' => 2200]],
        ));
        self::assertSame('ru-tax-2026', $capturedSnapshots['invoice:pay-tax-2026']['taxPolicyVersion']);
        self::assertSame('RU_VAT_22', $capturedSnapshots['invoice:pay-tax-2026']['lines'][0]['taxCode']);
        self::assertSame('0.2200', $capturedSnapshots['invoice:pay-tax-2026']['lines'][0]['rateDecimal']);

        // 2. Non-educational USN Art. 145 exemption -> MUST freeze RU_EXEMPT_USN_ART_145 (NEVER RU_EXEMPT_EDU_ART_149_2_14)!
        $facadeUsn = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:'.$schoolUsn,
                'authority_epoch' => 1,
                'billing_account_ref' => 'billing_account:'.$schoolUsn,
                'seller_snapshot' => [
                    'legalName' => 'OOO USN School',
                    'taxId' => '7702223334',
                    'taxRegime' => 'usn_6',
                    'vatPayerStatus' => 'exempt',
                    'exemptionGround' => 'usn_art_145_exempt',
                ],
            ],
            db: $db,
        );
        $facadeUsn->issueB2bInvoice(new CheckoutPaymentRequest(
            paymentReference: 'pay-tax-usn',
            orderRef: 'ord-tax-usn',
            orderNumber: 'ORD-T2',
            amountMinor: 10000,
            currency: 'RUB',
            customerRef: 'school:'.$schoolUsn,
            placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
            customerEmail: 'b@school.test',
            taxMinor: 0,
            lines: [['id' => 'l1', 'component' => 'subscription.base', 'name' => 'Service', 'quantity' => 1, 'total' => 10000, 'tax' => 0]],
        ));
        self::assertSame('RU_EXEMPT_USN_ART_145', $capturedSnapshots['invoice:pay-tax-usn']['lines'][0]['taxCode']);
        self::assertSame('Без НДС (ст. 145 НК РФ)', $capturedSnapshots['invoice:pay-tax-usn']['noTaxReason']);

        // 3. NPD seller -> RU_EXEMPT_NPD_422_FZ; zero-rated export on OSNO -> RU_VAT_0.
        $facadeNpd = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:school:'.$schoolNpd,
                'authority_epoch' => 1,
                'billing_account_ref' => 'billing_account:'.$schoolNpd,
            ],
            db: $db,
        );
        $facadeNpd->issueB2bInvoice(new CheckoutPaymentRequest(
            paymentReference: 'pay-tax-npd',
            orderRef: 'ord-tax-npd',
            orderNumber: 'ORD-T3',
            amountMinor: 5000,
            currency: 'RUB',
            customerRef: 'school:'.$schoolNpd,
            placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
            customerEmail: 'b@school.test',
            taxMinor: 0,
            lines: [['id' => 'l1', 'component' => 'tutoring.session', 'name' => 'Session', 'quantity' => 1, 'total' => 5000, 'tax' => 0]],
        ));
        self::assertSame('RU_EXEMPT_NPD_422_FZ', $capturedSnapshots['invoice:pay-tax-npd']['lines'][0]['taxCode']);

        // 4. Stale 20% VAT quote in Dec 2026 (net=10000, tax=2000 instead of 2200) -> MUST be rejected BEFORE Step 0!
        try {
            $facadeOsno->issueB2bInvoice(new CheckoutPaymentRequest(
                paymentReference: 'pay-tax-bad-20',
                orderRef: 'ord-tax-bad-20',
                orderNumber: 'ORD-T4',
                amountMinor: 12000,
                currency: 'RUB',
                customerRef: 'school:'.$schoolOsno,
                placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                customerEmail: 'b@school.test',
                taxMinor: 2000,
                lines: [['id' => 'l1', 'component' => 'subscription.base', 'name' => 'Service', 'quantity' => 1, 'total' => 12000, 'tax' => 2000]],
            ));
            self::fail('Expected DomainException when 2026 tax quote uses stale 20% VAT.');
        } catch (DomainException $e) {
            self::assertStringContainsString('Invoice tax snapshot differs from the accepted quote', $e->getMessage());
        }
        self::assertNull($db->table('bil_acquisitions')->where('payment_ref', 'pay-tax-bad-20')->first());

        // 5. Unverified zero-tax quote on standard OSNO seller -> MUST be rejected BEFORE Step 0!
        try {
            $facadeOsno->issueB2bInvoice(new CheckoutPaymentRequest(
                paymentReference: 'pay-tax-unverified-zero',
                orderRef: 'ord-tax-unverified-zero',
                orderNumber: 'ORD-T5',
                amountMinor: 10000,
                currency: 'RUB',
                customerRef: 'school:'.$schoolOsno,
                placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                customerEmail: 'b@school.test',
                taxMinor: 0,
                lines: [['id' => 'l1', 'component' => 'subscription.base', 'name' => 'Service', 'quantity' => 1, 'total' => 10000, 'tax' => 0]],
            ));
            self::fail('Expected DomainException when OSNO seller submits unexempt zero-tax line.');
        } catch (DomainException $e) {
            self::assertStringContainsString('Invoice tax snapshot differs from the accepted quote', $e->getMessage());
        }
        self::assertNull($db->table('bil_acquisitions')->where('payment_ref', 'pay-tax-unverified-zero')->first());
    }

    public function test_m6_projection_ahead_of_cursor_and_duplicate_refund_under_halted_cursor_block_positive_confirmation(): void
    {
        $db = $this->createSqliteDb();
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x3f", 32));
        $http = new Factory;
        $http->fake(function ($request) use ($serverPair) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'receipt' => null]);
            }

            return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'receipts' => []]);
        })->preventStrayRequests();

        $seller = 'seller:school:A';
        $transport = $this->makeTransport($http, $serverPair);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST, sellerEpochs: [$seller => 5]),
            sellerResolver: static fn (): array => ['seller_ref' => $seller, 'authority_epoch' => 5],
            db: $db,
        );

        // Probe 1 (M6): saga.state=succeeded, min_required_seq=55, cursor.applied_seq=60, projection.source_seq=65,
        // projection.execution_state=canceled, verified_dispatch.verified_amount_minor=150000 -> MUST return pending!
        $payAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-proj-ahead');
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $payAcqId,
            'seller_ref' => $seller,
            'authority_epoch' => 5,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-ahead',
            'payment_ref' => 'pay-proj-ahead',
            'state' => 'succeeded',
            'version' => 4,
            'min_required_seq' => 55,
            'invoice_ref' => 'invoice:pay-proj-ahead',
            'execution_id' => BilliumRustPaymentFacade::executionIdFor($payAcqId, 'pay-proj-ahead'),
            'external_payment_ref' => 'yk_ahead_1',
            'replay_payload' => json_encode([
                'currency' => 'RUB',
                'amount_minor' => 150000,
                'verified_dispatch' => [
                    'external_payment_ref' => 'yk_ahead_1',
                    'execution_id' => BilliumRustPaymentFacade::executionIdFor($payAcqId, 'pay-proj-ahead'),
                    'provider_status' => 'succeeded',
                    'verified_amount_minor' => 150000,
                    'verified_currency' => 'RUB',
                ],
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $db->table('bil_projection_cursors')->insert([
            'seller_ref' => $seller,
            'applied_seq' => 60,
            'halted_gap' => 0,
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $db->table('bil_payment_reconcile_projections')->insert([
            'seller_ref' => $seller,
            'operation_ref' => 'pay-proj-ahead',
            'billing_account_ref' => 'acc:1',
            'invoice_ref' => 'invoice:pay-proj-ahead',
            'currency' => 'RUB',
            'captured_minor' => 0,
            'refunded_minor' => 0,
            'allocated_minor' => 0,
            'observed_state' => 'canceled',
            'execution_state' => 'canceled',
            'has_open_discrepancy' => 0,
            'source_seq' => 65,
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        $status = $facade->findPaymentByReference('pay-proj-ahead');
        self::assertSame('pending', $status?->status);
        self::assertNull($status?->capturedMinor);

        // Probe 2 (M6): cursor.halted_gap=true with succeeded refund -> BOTH findRefundByReference() AND duplicate
        // initiateRefund() MUST return pending (NEVER succeeded)!
        $db->table('bil_projection_cursors')->where('seller_ref', $seller)->update(['halted_gap' => 1]);
        $refRef = 'ref-halted-1';
        $refAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, $refRef);
        $db->table('trf_grant_freezes')->insert([
            'id' => 'frz-halted-1',
            'space_id' => null,
            'amount_minor' => '50000',
            'state' => 'frozen',
            'reason' => 'checkout_refund',
            'evidence_ref' => (new TarifflerRef('edufy', 'refund', $refRef))->key(),
        ]);
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $refAcqId,
            'seller_ref' => $seller,
            'authority_epoch' => 5,
            'acquisition_kind' => BilliumRustPaymentFacade::KIND_REFUND,
            'shadow_only' => 0,
            'order_ref' => 'ord-ahead',
            'payment_ref' => $refRef,
            'state' => 'succeeded',
            'version' => 4,
            'min_required_seq' => 55,
            'execution_id' => BilliumRustPaymentFacade::refundExecutionIdFor($refAcqId, $refRef),
            'external_payment_ref' => 'yk_ref_1',
            'replay_payload' => json_encode([
                'currency' => 'RUB',
                'amount_minor' => 50000,
                'original_payment_ref' => 'pay-proj-ahead',
                'freeze_token' => 'frz-halted-1',
                'verified_dispatch' => [
                    'external_payment_ref' => 'yk_ref_1',
                    'execution_id' => BilliumRustPaymentFacade::refundExecutionIdFor($refAcqId, $refRef),
                    'provider_status' => 'succeeded',
                    'verified_amount_minor' => 50000,
                    'verified_currency' => 'RUB',
                ],
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        $lookupRefund = $facade->findRefundByReference($refRef);
        self::assertSame('pending', $lookupRefund?->status);

        $retryRefund = $facade->initiateRefund(new CheckoutRefundRequest(
            refundReference: $refRef,
            paymentReference: 'pay-proj-ahead',
            amountMinor: 50000,
            currency: 'RUB',
            reason: 'duplicate_check',
            requestedAt: new DateTimeImmutable('2026-12-14T10:05:00Z'),
            freezeToken: 'frz-halted-1',
        ));
        self::assertSame('pending', $retryRefund->status);
    }

    public function test_m1_facade_and_reconciler_abort_when_competing_compensation_commits_between_cas_update_and_reload(): void
    {
        // Part 1: BilliumRustPaymentFacade — competing writer transitions `intent_declared` v3 -> `unknown` v4
        // (with compensation_intent) -> `compensated` v5 SPECIFICALLY between the facade's Step 2 UPDATE and reload.
        $pdo1 = new PDO('sqlite::memory:');
        $pdo1->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->initSqliteSchema($pdo1);

        $schoolUuid = '11111111-1111-4111-8111-111111111111';
        $seller = 'seller:school:'.$schoolUuid;
        $acqId1 = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-m1-race-facade');
        $injectedFacadeRace = false;

        $db1 = new class($pdo1, $acqId1, $seller, $injectedFacadeRace) extends SQLiteConnection
        {
            private bool $fired = false;

            public function __construct(
                PDO $pdo,
                private string $targetAcqId,
                private string $targetSeller,
                private bool &$firedOut,
            ) {
                parent::__construct($pdo, ':memory:', '', ['driver' => 'sqlite']);
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $affected = parent::affectingStatement($query, $bindings);
                // Intercept RIGHT AFTER Step 2 `intent_declared` UPDATE commits (affected=1, version->3),
                // BEFORE the facade's subsequent SELECT reload!
                if (! $this->fired
                    && $affected === 1
                    && str_contains($query, 'UPDATE bil_acquisitions SET state = ?')
                    && ($bindings[0] ?? null) === 'intent_declared'
                ) {
                    $this->fired = true;
                    $this->firedOut = true;
                    $row = $this->table('bil_acquisitions')
                        ->where('acquisition_id', $this->targetAcqId)
                        ->where('seller_ref', $this->targetSeller)
                        ->first();
                    $replay = BilliumRustPaymentFacade::decodeReplayPayload($row->replay_payload ?? []);
                    $replay['compensation_intent'] = ['started_at' => '2026-12-14T10:01:00Z', 'reason' => 'competing_writer'];
                    parent::affectingStatement(
                        'UPDATE bil_acquisitions SET state = ?, version = version + 1, replay_payload = ? WHERE acquisition_id = ? AND seller_ref = ?',
                        ['unknown', json_encode($replay, JSON_THROW_ON_ERROR), $this->targetAcqId, $this->targetSeller],
                    );
                    parent::affectingStatement(
                        'UPDATE bil_acquisitions SET state = ?, version = version + 1 WHERE acquisition_id = ? AND seller_ref = ?',
                        ['compensated', $this->targetAcqId, $this->targetSeller],
                    );
                }

                return $affected;
            }
        };
        $this->seedBillingProfile($db1, $schoolUuid, 'school', 'billing_account:'.$schoolUuid, 'osno');

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x51", 32));
        $facadeOps = [];
        $http1 = new Factory;
        $http1->fake(function ($request) use ($serverPair, &$facadeOps) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = (string) ($body['command']['operation'] ?? '');
            $facadeOps[] = $op;
            if ($op === 'dispatchPayment') {
                self::fail('Facade MUST NOT submit dispatchPayment after observing competing compensated v5 on reload');
            }

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => $op === 'issueInvoiceForObligation' ? '21' : '22',
                'receipt' => ['invoiceRef' => 'invoice:pay-m1-race-facade'],
            ]);
        })->preventStrayRequests();

        $transport1 = $this->makeTransport($http1, $serverPair);
        $config = new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST, sellerEpochs: [$seller => 1]);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport1),
            execution: new ExecutionTaskClient($transport1),
            recovery: new ReceiptRecoveryClient($transport1),
            config: $config,
            sellerResolver: static fn (): array => ['seller_ref' => $seller, 'authority_epoch' => 1],
            db: $db1,
        );

        $status = $facade->initiateAcquiringPayment($this->sampleRequest('pay-m1-race-facade', 'ord-m1-race-facade'));
        self::assertTrue($injectedFacadeRace, 'Competing transition between UPDATE and reload must have fired');
        self::assertSame(['issueInvoiceForObligation', 'declareSettlementIntent'], $facadeOps);
        self::assertSame('cancelled', $status->status);
        $finalRow1 = $db1->table('bil_acquisitions')->where('acquisition_id', $acqId1)->first();
        self::assertSame('compensated', $finalRow1->state);
        self::assertSame(5, (int) $finalRow1->version);

        // Part 2: AcquisitionSagaReconciler — identical race between intermediate `intent_declared` UPDATE and reload.
        $pdo2 = new PDO('sqlite::memory:');
        $pdo2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->initSqliteSchema($pdo2);
        $acqId2 = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-m1-race-reconciler');
        $injectedReconcilerRace = false;

        $db2 = new class($pdo2, $acqId2, $seller, $injectedReconcilerRace) extends SQLiteConnection
        {
            private bool $fired = false;

            public function __construct(
                PDO $pdo,
                private string $targetAcqId,
                private string $targetSeller,
                private bool &$firedOut,
            ) {
                parent::__construct($pdo, ':memory:', '', ['driver' => 'sqlite']);
            }

            public function affectingStatement($query, $bindings = []): int
            {
                $affected = parent::affectingStatement($query, $bindings);
                if (! $this->fired
                    && $affected === 1
                    && str_contains($query, 'UPDATE bil_acquisitions SET state = ?')
                    && ($bindings[0] ?? null) === 'intent_declared'
                ) {
                    $this->fired = true;
                    $this->firedOut = true;
                    parent::affectingStatement(
                        'UPDATE bil_acquisitions SET state = ?, version = version + 1 WHERE acquisition_id = ? AND seller_ref = ?',
                        ['compensated', $this->targetAcqId, $this->targetSeller],
                    );
                }

                return $affected;
            }
        };

        $replay2 = [
            'acquisition_id' => $acqId2,
            'acquisition_kind' => 'acquiring',
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'billing_account_ref' => 'billing_account:'.$schoolUuid,
            'payment_ref' => 'pay-m1-race-reconciler',
            'order_ref' => 'ord-m1-race-reconciler',
            'obligation_ref' => 'debt:pay-m1-race-reconciler',
            'invoice_ref' => 'invoice:pay-m1-race-reconciler',
            'legal_document_ref' => 'legal:pay-m1-race-reconciler',
            'intent_ref' => 'intent:pay-m1-race-reconciler',
            'execution_id' => BilliumRustPaymentFacade::executionIdFor($acqId2, 'pay-m1-race-reconciler'),
            'provider' => 'yookassa',
            'component_ref' => 'subscription.base',
            'currency' => 'RUB',
            'amount_minor' => 122000,
            'tax_minor' => 22000,
            'terms_digest' => 'sha256:'.hash('sha256', 'm1-rec'),
            'placed_at' => '2026-12-14T10:00:00.000000Z',
            'document_profile' => 'ru_b2c_individual',
            'document_type' => 'invoice',
            'closing_act' => false,
            'shadow_only' => false,
            'seller_snapshot' => ['legalName' => 'School', 'taxId' => '7701234567'],
            'buyer_snapshot' => ['email' => 'parent@school.test'],
            'tax_snapshot' => ['lines' => []],
            'terms_snapshot' => [],
            'lines' => [],
        ];
        $db2->table('bil_acquisitions')->insert([
            'acquisition_id' => $acqId2,
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-m1-race-reconciler',
            'payment_ref' => 'pay-m1-race-reconciler',
            'state' => 'unknown',
            'version' => 2,
            'min_required_seq' => 21,
            'invoice_ref' => 'invoice:pay-m1-race-reconciler',
            'execution_id' => null,
            'replay_payload' => json_encode($replay2, JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        $reconcilerOps = [];
        $http2 = new Factory;
        $http2->fake(function ($request) use ($serverPair, &$reconcilerOps, $acqId2) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                if (($body['commandKey'] ?? null) === BilliumRustPaymentFacade::commandKey($acqId2, BilliumRustPaymentFacade::STEP_INVOICE)) {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '21',
                        'receipt' => ['invoiceRef' => 'invoice:pay-m1-race-reconciler', 'journal_seq' => '21'],
                    ]);
                }

                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '21', 'receipt' => null]);
            }
            if (($body['query'] ?? null) === 'listByCausation') {
                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '21', 'receipts' => []]);
            }
            $op = (string) ($body['command']['operation'] ?? '');
            $reconcilerOps[] = $op;
            if ($op === 'dispatchPayment') {
                self::fail('Reconciler MUST NOT submit dispatchPayment after competing compensation between UPDATE and reload');
            }

            return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '22', 'receipt' => ['status' => 'ok']]);
        })->preventStrayRequests();

        $transport2 = $this->makeTransport($http2, $serverPair);
        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($transport2),
            execution: new ExecutionTaskClient($transport2),
            recovery: new ReceiptRecoveryClient($transport2),
            config: $config,
            db: $db2,
        );

        $row2 = (array) $db2->table('bil_acquisitions')->where('acquisition_id', $acqId2)->first();
        $res2 = $reconciler->reconcileOne($row2);
        self::assertTrue($injectedReconcilerRace, 'Reconciler UPDATE->reload competing transition must have fired');
        self::assertSame(['declareSettlementIntent'], $reconcilerOps);
        self::assertSame('compensated', $res2['outcome']);
    }

    public function test_m2_central_seller_rejects_ambiguous_verified_platform_entities_and_duplicate_default_profiles_before_step0(): void
    {
        $db = $this->createSqliteDb();
        $otherPlatformUuid = '88888888-8888-4888-8888-888888888888';
        $expectedPlatformUuid = '99999999-9999-4999-8999-999999999999';
        $schoolUuid = '11111111-1111-4111-8111-111111111111';

        // Insert TWO verified platform_seller entities (Other Platform first, then OOO Edufy Platform).
        $this->seedBillingProfile($db, $otherPlatformUuid, 'platform_seller', 'acct:platform_seller:'.$otherPlatformUuid, 'osno', 'Other Platform', '7701112223');
        $this->seedBillingProfile($db, $expectedPlatformUuid, 'platform_seller', 'acct:platform_seller:'.$expectedPlatformUuid, 'osno', 'OOO Edufy Platform', '7709998887');
        $this->seedBillingProfile($db, $schoolUuid, 'school', 'billing_account:'.$schoolUuid, 'osno', 'MBOU School #42', '7701234567');

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x52", 32));
        $rustCalls = 0;
        $capturedSeller = null;
        $http = new Factory;
        $http->fake(function ($request) use ($serverPair, &$rustCalls, &$capturedSeller) {
            $rustCalls++;
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $capturedSeller = $body['command']['input']['createInvoice']['snapshot']['sellerSnapshot']['legalName'] ?? null;

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '76',
                'receipt' => ['invoiceRef' => 'invoice:b2b-central-ambig'],
            ]);
        })->preventStrayRequests();

        $runtime = $this->makeTenantRuntime(ContextState::missing());
        $transport = $this->makeTransport($http, $serverPair);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                sellerEpochs: ['seller:edufy_platform' => 1],
            ),
            tenant: $runtime,
            db: $db,
        );

        // Part 1: Ambiguous platform_seller ownership MUST fail closed BEFORE Step 0 (0 rows, 0 Rust calls)!
        $thrown = null;
        try {
            $runtime->run(
                Selection::central(new ProfileRef('laravel-scoped', 1)),
                new Purpose('billing:test'),
                fn () => $facade->issueB2bInvoice($this->sampleRequest('b2b-ambig-1', 'ord-ambig-1')),
            );
        } catch (DomainException $e) {
            $thrown = $e;
        }
        self::assertInstanceOf(DomainException::class, $thrown);
        self::assertStringContainsString('Ambiguous seller legal entity ownership', $thrown->getMessage());
        self::assertSame(0, $rustCalls, 'Ambiguous platform seller must make zero Rust calls');
        self::assertSame(0, $db->table('bil_acquisitions')->count(), 'Ambiguous platform seller must abort BEFORE Step 0');

        // Part 2: Explicit seller_owner_id disambiguates deterministically to OOO Edufy Platform.
        $explicitFacade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                sellerEpochs: ['seller:edufy_platform' => 1],
            ),
            sellerResolver: static fn (): array => [
                'seller_ref' => 'seller:edufy_platform',
                'authority_epoch' => 1,
                'seller_owner_id' => $expectedPlatformUuid,
            ],
            db: $db,
        );
        $explicitFacade->issueB2bInvoice($this->sampleRequest('b2b-explicit-1', 'ord-explicit-1'));
        self::assertSame('OOO Edufy Platform', $capturedSeller);
        self::assertSame(1, $rustCalls);

        // Part 3: Single platform_seller with TWO active default billing profiles MUST also fail BEFORE Step 0!
        $db->table('bil_legal_entities')->where('owner_id', $otherPlatformUuid)->delete();
        $db->table('bil_billing_profiles')->insert([
            'id' => 'bp-dup-platform',
            'legal_entity_id' => 'le-platform_seller-'.$expectedPlatformUuid,
            'billium_account_ref' => 'acct:platform_seller:dup',
            'bank_name' => 'Duplicate Bank',
            'bik' => '044525999',
            'account_number' => '40702810900000000009',
            'corr_account_number' => '30101810900000000999',
            'contact_email' => 'dup@edufy.test',
            'is_default' => 1,
            'archived_at' => null,
        ]);

        $dupThrown = null;
        try {
            $runtime->run(
                Selection::central(new ProfileRef('laravel-scoped', 1)),
                new Purpose('billing:test'),
                fn () => $facade->issueB2bInvoice($this->sampleRequest('b2b-ambig-prof-1', 'ord-ambig-prof-1')),
            );
        } catch (DomainException $e) {
            $dupThrown = $e;
        }
        self::assertInstanceOf(DomainException::class, $dupThrown);
        self::assertStringContainsString('Ambiguous default billing profile', $dupThrown->getMessage());
        self::assertSame(1, $rustCalls, 'Duplicate default profile must make zero Rust calls');
        self::assertNull($db->table('bil_acquisitions')->where('payment_ref', 'b2b-ambig-prof-1')->first());
    }

    private function makeTenantRuntime(ContextState $initial): TenantRuntime
    {
        return new class($initial) implements TenantRuntime
        {
            /** @var list<ContextState> */
            private array $stack;

            public function __construct(ContextState $initial)
            {
                $this->stack = [$initial];
            }

            public function current(): ContextState
            {
                return $this->stack[array_key_last($this->stack)];
            }

            public function enter(Selection $selection, Purpose $purpose): FrameToken
            {
                $state = $selection->mode === IsolationMode::Central
                    ? ContextState::central()
                    : ContextState::active(new IsolationContext(
                        IsolationMode::Tenant,
                        $selection->identity,
                        $selection->expectedProfile,
                        new BindingExpectation('db:commerce', 'inc-1', 'rev-1'),
                    ));
                $this->stack[] = $state;

                return new FrameToken(count($this->stack));
            }

            public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed
            {
                $token = $this->enter($selection, $purpose);
                try {
                    return $callback($this->current());
                } finally {
                    $this->restore($token);
                }
            }

            public function restore(FrameToken $token): void
            {
                if (count($this->stack) > 1) {
                    array_pop($this->stack);
                }
            }
        };
    }

    private function seedBillingProfile(
        SQLiteConnection $db,
        string $ownerId,
        string $ownerType,
        string $accountRef,
        string $taxRegime = 'osno',
        string $legalName = 'OOO School Alpha',
        string $inn = '7701234567',
        ?string $eduLicenseNumber = null,
        ?string $eduLicenseIssuedAt = null,
    ): void {
        $entityId = 'le-'.$ownerType.'-'.$ownerId;
        $db->table('bil_legal_entities')->insert([
            'id' => $entityId,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'status' => 'verified',
            'legal_name' => $legalName,
            'legal_address' => 'Moscow, Lenina 1',
            'inn' => $inn,
            'kpp' => '770101001',
            'tax_regime' => $taxRegime,
            'edu_license_number' => $eduLicenseNumber,
            'edu_license_issued_at' => $eduLicenseIssuedAt,
        ]);
        $db->table('bil_billing_profiles')->insert([
            'id' => 'bp-'.$ownerType.'-'.$ownerId,
            'legal_entity_id' => $entityId,
            'billium_account_ref' => $accountRef,
            'bank_name' => 'AO Alfa-Bank',
            'bik' => '044525225',
            'account_number' => '40702810900000000001',
            'corr_account_number' => '30101810200000000593',
            'contact_email' => 'finance@school.test',
            'is_default' => 1,
            'archived_at' => null,
        ]);
    }

    private function createSqliteDb(bool $withOutbox = true): SQLiteConnection
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->initSqliteSchema($pdo, $withOutbox);

        return new SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);
    }

    private function initSqliteSchema(PDO $pdo, bool $withOutbox = true): void
    {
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
                amount_minor TEXT NOT NULL DEFAULT '1000',
                state TEXT NOT NULL,
                reason TEXT NOT NULL,
                evidence_ref TEXT NOT NULL
            );
            CREATE TABLE bil_legal_entities (
                id TEXT PRIMARY KEY,
                owner_type TEXT NOT NULL,
                owner_id TEXT NOT NULL,
                status TEXT NOT NULL,
                legal_name TEXT NOT NULL,
                legal_address TEXT,
                inn TEXT,
                kpp TEXT,
                tax_regime TEXT NOT NULL DEFAULT 'osno',
                edu_license_number TEXT,
                edu_license_issued_at TEXT
            );
            CREATE TABLE bil_billing_profiles (
                id TEXT PRIMARY KEY,
                legal_entity_id TEXT NOT NULL,
                billium_account_ref TEXT NOT NULL,
                bank_name TEXT,
                bik TEXT,
                account_number TEXT,
                corr_account_number TEXT,
                eks_account_number TEXT,
                contact_email TEXT,
                is_default INTEGER NOT NULL DEFAULT 1,
                archived_at TEXT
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
            taxMinor: 27049,
            lines: [
                [
                    'id' => 'line-1',
                    'component' => 'subscription.base',
                    'name' => 'School Portal Plan',
                    'quantity' => 1,
                    'total' => 150000,
                    'tax' => 27049,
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
    private function signedJson(string $serverPair, array $payload, int $status = 200, string $contentType = 'application/json'): PromiseInterface
    {
        $canonical = (new JCS)->canonicalizeValue($payload);
        $sig = sodium_crypto_sign_detached($canonical, sodium_crypto_sign_secretkey($serverPair));

        return Factory::response($canonical, $status, [
            'Content-Type' => $contentType,
            SignatureKeys::HEADER => 'ed25519;kid=server;sig='.sodium_bin2base64($sig, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
        ]);
    }
}
