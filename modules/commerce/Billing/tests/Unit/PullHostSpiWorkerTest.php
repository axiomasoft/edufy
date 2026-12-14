<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Accredify\JsonCanonicalize\JCS;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Infrastructure\Billium\Documents\DeterministicPdf;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billing\Infrastructure\Billium\Runtime\CheckoutFinancialCaller;
use Billing\Infrastructure\Billium\Runtime\EdufyCallerContext;
use Billing\Infrastructure\Billium\Runtime\EdufyFinancialAuthorityEvidence;
use Billing\Infrastructure\Billium\Runtime\FinancialSessionAuthorityClient;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runner\StoredOutcome;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Data\RenderDocumentInput;
use Billium\Documents\Data\RenderedArtifact;
use Billium\Execution\Contracts\Fiscal\FiscalDriver;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Contracts\WriterAdmission;
use Billium\Execution\Data\CapabilityDetails;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\DispatchRequest;
use Billium\Execution\Data\DispatchTicket;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\Fiscal\FiscalCallbackEnvelope;
use Billium\Execution\Data\Fiscal\FiscalCallbackVerification;
use Billium\Execution\Data\Fiscal\FiscalDriverCapabilities;
use Billium\Execution\Data\Fiscal\FiscalDriverResult;
use Billium\Execution\Data\Fiscal\FiscalIntentRecord;
use Billium\Execution\Data\Fiscal\FiscalLookupRequest;
use Billium\Execution\Data\Fiscal\FiscalRegisterRequest;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\MerchantRevisionPolicy;
use Billium\Execution\Data\ResolvedCredentials;
use Billium\Execution\Data\SecretRef;
use Billium\Execution\Enums\CaptureMode;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\Fiscal\FiscalCallbackTrustStrategy;
use Billium\Execution\Enums\Fiscal\FiscalDriverOutcomeState;
use Billium\Execution\Enums\Fiscal\FiscalIntentState;
use Billium\Execution\Enums\Fiscal\FiscalReceiptKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use Billium\Execution\Enums\ProviderEvidenceMode;
use Billium\Execution\Enums\QualificationMode;
use Billium\Execution\Internal\Merchants\DatabaseMerchantRegistry;
use Billium\Execution\Internal\Storage\DatabaseExecutionStore;
use Billium\Execution\Internal\Storage\ExecutionCodec;
use Billium\Execution\Internal\Storage\ExecutionTables;
use Billium\Execution\Internal\Storage\MerchantRevisionStorage;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use Closure;
use DateTimeImmutable;
use DomainException;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Container\Container;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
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

final class PullHostSpiWorkerTest extends TestCase
{
    private ?Container $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
            Facade::setFacadeApplication($this->previousContainer);
        }
        parent::tearDown();
    }

    public function test_production_yookassa_charge_and_refund_egress_with_intercepted_http_and_persisted_confirmation_url(): void
    {
        $db = $this->createSqliteDb();
        $seller = 'seller:school:11111111-1111-4111-8111-111111111111';
        $chargeAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-01');
        $refundAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'ref-01');
        $chargeExecId = BilliumRustPaymentFacade::executionIdFor($chargeAcqId, 'pay-01');
        $refundExecId = BilliumRustPaymentFacade::refundExecutionIdFor($refundAcqId, 'ref-01');

        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $chargeAcqId,
            'seller_ref' => $seller,
            'authority_epoch' => 3,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-01',
            'payment_ref' => 'pay-01',
            'state' => 'admitted',
            'version' => 4,
            'min_required_seq' => 40,
            'invoice_ref' => 'invoice:pay-01',
            'execution_id' => $chargeExecId,
            'external_payment_ref' => null,
            'confirmation_url' => null,
            'replay_payload' => json_encode([
                'acquisition_id' => $chargeAcqId,
                'payment_ref' => 'pay-01',
                'execution_id' => $chargeExecId,
                'provider' => 'yookassa',
                'amount_minor' => 150000,
                'currency' => 'RUB',
                'shadow_only' => false,
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $refundAcqId,
            'seller_ref' => $seller,
            'authority_epoch' => 3,
            'acquisition_kind' => 'refund',
            'shadow_only' => 0,
            'order_ref' => 'ord-01',
            'payment_ref' => 'ref-01',
            'state' => 'admitted',
            'version' => 2,
            'min_required_seq' => 43,
            'invoice_ref' => 'invoice:pay-01',
            'execution_id' => $refundExecId,
            'external_payment_ref' => null,
            'confirmation_url' => null,
            'replay_payload' => json_encode([
                'acquisition_id' => $refundAcqId,
                'payment_ref' => 'ref-01',
                'original_payment_ref' => 'pay-01',
                'original_amount_minor' => 150000,
                'execution_id' => $refundExecId,
                'provider' => 'yookassa',
                'amount_minor' => 50000,
                'currency' => 'RUB',
                'shadow_only' => false,
                'freeze_token' => 'frz_01',
                'tariffler_space_id' => 'edufy',
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:02:00+00',
            'updated_at' => '2026-12-14 10:02:00+00',
        ]);
        $db->table('trf_grant_freezes')->insert([
            'id' => 'frz_01',
            'space_id' => 'edufy',
            'amount_minor' => '50000',
            'state' => 'frozen',
            'reason' => 'checkout_refund',
            'evidence_ref' => (new TarifflerRef('edufy', 'refund', 'ref-01'))->key(),
        ]);

        // Intercept real EdufyDispatchEgress -> Http::... requests (NO paymentDispatcher closure!).
        $pspRequests = [];
        $httpFacadeFactory = new Factory;
        $httpFacadeFactory->fake(function ($request) use (&$pspRequests, $seller, $chargeExecId, $refundExecId) {
            $pspRequests[] = [
                'method' => $request->method(),
                'url' => $request->url(),
                'auth' => $request->header('Authorization')[0] ?? '',
                'idempotence_key' => $request->header('Idempotence-Key')[0] ?? '',
                'body' => json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR),
            ];
            if ($request->url() === 'https://api.yookassa.ru/v3/payments') {
                return Factory::response([
                    'id' => 'yk_pay_999',
                    'status' => 'pending',
                    'test' => true,
                    'amount' => ['value' => '1500.00', 'currency' => 'RUB'],
                    'recipient' => ['account_id' => 'shop_42'],
                    'metadata' => [
                        'operation' => 'pay-01',
                        'execution_id' => $chargeExecId,
                        'seller_ref' => $seller,
                        'kind' => 'charge',
                    ],
                    'confirmation' => [
                        'type' => 'redirect',
                        'confirmation_url' => 'https://yookassa.ru/checkout/payments/yk_pay_999',
                    ],
                ], 200);
            }
            if ($request->url() === 'https://api.yookassa.ru/v3/refunds') {
                return Factory::response([
                    'id' => 'yk_ref_555',
                    'status' => 'succeeded',
                    'payment_id' => 'yk_pay_999',
                    'amount' => ['value' => '500.00', 'currency' => 'RUB'],
                    'metadata' => [
                        'operation' => 'ref-01',
                        'original_operation' => 'pay-01',
                        'execution_id' => $refundExecId,
                        'seller_ref' => $seller,
                        'kind' => 'refund',
                    ],
                ], 200);
            }
            self::fail('Unexpected PSP URL: '.$request->url());
        })->preventStrayRequests();

        $this->bootMinimalFacades($httpFacadeFactory, $db);

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x41", 32));
        $rustHttp = new Factory;
        $rustCompleted = [];
        $rustHttp->fake(function ($request) use ($serverPair, &$rustCompleted, $chargeAcqId, $chargeExecId, $refundAcqId, $refundExecId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];

            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '41',
                    'tasks' => [
                        [
                            'task_id' => 'tsk_charge_01',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'lease_tok_1',
                            'authority_epoch' => 3,
                            'causation_ref' => $chargeAcqId,
                            'payload' => [
                                'provider' => 'yookassa',
                                'operation_kind' => 'charge',
                                'acquisition_id' => $chargeAcqId,
                                'operation_ref' => 'pay-01',
                                'order_ref' => 'ord-01',
                                'execution_id' => $chargeExecId,
                                'amount_minor' => 150000,
                                'currency' => 'RUB',
                                'shadow_only' => false,
                            ],
                        ],
                        [
                            'task_id' => 'tsk_refund_01',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'lease_tok_2',
                            'authority_epoch' => 3,
                            'causation_ref' => $refundAcqId,
                            'payload' => [
                                'provider' => 'yookassa',
                                'operation_kind' => 'refund',
                                'acquisition_id' => $refundAcqId,
                                'refund_ref' => 'ref-01',
                                'original_payment_ref' => 'pay-01',
                                'execution_id' => $refundExecId,
                                'amount_minor' => 50000,
                                'currency' => 'RUB',
                                'reason' => 'customer_return',
                                'freeze_token' => 'MUST_NEVER_LEAK',
                                'shadow_only' => false,
                            ],
                        ],
                    ],
                ]);
            }

            if ($op === 'completeHostTask') {
                $rustCompleted[$body['command']['input']['task_id']] = $body['command']['input']['result'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '45',
                    'task_id' => $body['command']['input']['task_id'],
                    'state' => 'completed',
                ]);
            }

            self::fail("Unexpected Rust operation {$op}");
        })->preventStrayRequests();

        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            outgoingEnabled: true,
            returnUrl: 'https://edufy.test/checkout/return',
            sellerEpochs: [$seller => 3],
        );

        $ticketCount = 0;
        $verifyCount = 0;
        $writer = $this->issuingWriterAdmission($ticketCount, $verifyCount);
        $egress = new EdufyDispatchEgress($writer);

        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
            config: $config,
            egress: $egress,
            merchantAuthResolver: static fn (): array => [
                'shopId' => 'shop_42',
                'secretKey' => 'live_secret_xyz',
                'returnUrl' => 'https://edufy.test/checkout/return',
                'method' => 'bank_card',
            ],
            db: $db,
            writer: $writer,
        );

        $stats = $worker->pollOnce($seller);

        self::assertSame(2, $stats['leased']);
        self::assertSame(2, $stats['completed']);
        self::assertSame(2, $ticketCount);
        self::assertGreaterThanOrEqual(4, $verifyCount);
        self::assertCount(2, $pspRequests);

        // B3: Charge went to /v3/payments with HTTP Basic auth, Idempotence-Key == execution_id, and exact YooKassa body.
        $chargeReq = $pspRequests[0];
        self::assertSame('https://api.yookassa.ru/v3/payments', $chargeReq['url']);
        self::assertSame('Basic '.base64_encode('shop_42:live_secret_xyz'), $chargeReq['auth']);
        self::assertSame($chargeExecId, $chargeReq['idempotence_key']);
        self::assertSame(['value' => '1500.00', 'currency' => 'RUB'], $chargeReq['body']['amount']);
        self::assertTrue($chargeReq['body']['capture']);
        self::assertSame('bank_card', $chargeReq['body']['payment_method_data']['type']);
        self::assertSame('https://edufy.test/checkout/return', $chargeReq['body']['confirmation']['return_url']);

        // B3: Refund went to /v3/refunds with payment_id=yk_pay_999, Basic auth, and ZERO freeze_token leakage!
        $refundReq = $pspRequests[1];
        self::assertSame('https://api.yookassa.ru/v3/refunds', $refundReq['url']);
        self::assertSame('Basic '.base64_encode('shop_42:live_secret_xyz'), $refundReq['auth']);
        self::assertSame($refundExecId, $refundReq['idempotence_key']);
        self::assertSame('yk_pay_999', $refundReq['body']['payment_id']);
        self::assertSame(['value' => '500.00', 'currency' => 'RUB'], $refundReq['body']['amount']);
        self::assertArrayNotHasKey('freeze_token', $refundReq['body']);

        // M8: Verified confirmation_url & external_payment_ref were persisted into bil_acquisitions!
        $chargeRow = $db->table('bil_acquisitions')->where('acquisition_id', $chargeAcqId)->first();
        self::assertSame('dispatched', $chargeRow->state);
        self::assertSame('yk_pay_999', $chargeRow->external_payment_ref);
        self::assertSame('https://yookassa.ru/checkout/payments/yk_pay_999', $chargeRow->confirmation_url);
        self::assertSame(45, (int) $chargeRow->min_required_seq);

        $refundRow = $db->table('bil_acquisitions')->where('acquisition_id', $refundAcqId)->first();
        self::assertSame('succeeded', $refundRow->state);
        self::assertSame('yk_ref_555', $refundRow->external_payment_ref);
    }

    public function test_blocks_real_payment_dispatch_when_outgoing_disabled_shadow_engine_or_shadow_task(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x42", 32));
        $completeCalls = 0;
        $egressCalls = 0;

        $makeHttp = function (array $tasks) use ($serverPair, &$completeCalls): Factory {
            $http = new Factory;
            $http->fake(function ($request) use ($serverPair, $tasks, &$completeCalls) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if ($body['command']['operation'] === 'completeHostTask') {
                    $completeCalls++;
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '51',
                    'tasks' => $tasks,
                ]);
            })->preventStrayRequests();

            return $http;
        };

        $dispatcher = static function () use (&$egressCalls): array {
            $egressCalls++;

            return ['unexpected' => true];
        };

        // Case 1: outgoing_enabled = false.
        $w1 = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($makeHttp([[
                'task_id' => 'tsk_blocked_01',
                'kind' => 'dispatch_payment',
                'lease_token' => 'tok_1',
                'authority_epoch' => 3,
                'payload' => ['provider' => 'yookassa', 'execution_id' => 'exec:1'],
            ]]), $serverPair)),
            config: new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST, outgoingEnabled: false, sellerEpochs: ['seller:school:A' => 3]),
            paymentDispatcher: $dispatcher,
        );
        $s1 = $w1->pollOnce('seller:school:A');
        self::assertSame(1, $s1['blocked_outgoing']);
        self::assertSame('blocked_outgoing_disabled', $s1['tasks'][0]['status']);

        // Case 2 (M3): engine = rust_shadow even if someone passes outgoingEnabled=true -> BLOCKED!
        $w2 = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($makeHttp([[
                'task_id' => 'tsk_blocked_02',
                'kind' => 'dispatch_payment',
                'lease_token' => 'tok_2',
                'authority_epoch' => 3,
                'payload' => ['provider' => 'yookassa', 'execution_id' => 'exec:2'],
            ]]), $serverPair)),
            config: new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST_SHADOW, outgoingEnabled: true, sellerEpochs: ['seller:school:A' => 3]),
            paymentDispatcher: $dispatcher,
        );
        $s2 = $w2->pollOnce('seller:school:A');
        self::assertSame(1, $s2['blocked_outgoing']);
        self::assertSame('blocked_outgoing_disabled', $s2['tasks'][0]['status']);

        // Case 3 (M3): engine = rust + outgoingEnabled = true, BUT task carries shadow_only=true (survived engine switch) -> BLOCKED!
        $w3 = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($makeHttp([[
                'task_id' => 'tsk_shadow_queued',
                'kind' => 'dispatch_payment',
                'lease_token' => 'tok_3',
                'authority_epoch' => 3,
                'payload' => ['provider' => 'yookassa', 'execution_id' => 'exec:shadow:3', 'shadow_only' => true],
            ]]), $serverPair)),
            config: new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST, outgoingEnabled: true, sellerEpochs: ['seller:school:A' => 3]),
            paymentDispatcher: $dispatcher,
        );
        $s3 = $w3->pollOnce('seller:school:A');
        self::assertSame(1, $s3['blocked_outgoing']);
        self::assertSame('blocked_shadow_only', $s3['tasks'][0]['status']);

        self::assertSame(0, $egressCalls);
        self::assertSame(0, $completeCalls);
    }

    public function test_production_render_document_renders_pdf_complies_with_files_schema_and_rejects_failed_storage(): void
    {
        $db = $this->createSqliteDb();
        $this->bootMinimalFacades(new Factory, $db);

        $sellerUuid = '11111111-1111-4111-8111-111111111111';
        $seller = 'seller:school:'.$sellerUuid;
        $accountUuid = '22222222-2222-4222-8222-222222222222';
        $nodeId = '33333333-3333-4333-8333-333333333333';
        $revisionId = '44444444-4444-4444-8444-444444444444';
        $blobUuid = '55555555-5555-4555-8555-555555555555';

        // Real DocumentRenderer producing a valid DeterministicPdf!
        $renderedInputs = [];
        $renderer = new class($renderedInputs) implements DocumentRenderer
        {
            /** @var list<RenderDocumentInput> */
            public array $inputs = [];

            public function __construct(private array &$sink) {}

            public function rendererName(): string
            {
                return 'edufy.primary-documents';
            }

            public function rendererVersion(): string
            {
                return '1';
            }

            public function render(RenderDocumentInput $input): RenderedArtifact
            {
                $this->inputs[] = $input;
                $this->sink[] = $input;
                $pdf = new DeterministicPdf;
                $pdf->paragraph('Invoice '.$input->legalNumber, 14);
                $bytes = $pdf->bytes('Invoice '.$input->legalNumber, new DateTimeImmutable('2026-12-14T10:00:00Z'), substr(hash('sha256', $input->legalDocumentRef), 0, 32));

                return new RenderedArtifact('application/pdf', $bytes, 'sha256:'.hash('sha256', $bytes));
            }
        };

        $contractsDir = dirname(__DIR__, 5).'/contracts';
        $catalog = new ContractCatalog($contractsDir);

        $history = [];
        $mock = new MockHandler([
            // First task succeeds: valid immutable storage confirmation (matching exact rendered sha256/size).
            function (\Psr\Http\Message\RequestInterface $req) use ($nodeId, $revisionId, $blobUuid) {
                $body = json_decode((string) $req->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $payload = $body['payload'];
                $rawBytes = base64_decode($payload['content_base64'], true);

                return new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'operation_id' => $body['operation_id'],
                    'status' => 'done',
                    'revision' => 1,
                    'data' => [
                        'result' => [
                            'drive_id' => '66666666-6666-4666-8666-666666666666',
                            'node_id' => $nodeId,
                            'file_id' => '77777777-7777-4777-8777-777777777777',
                            'revision_id' => $revisionId,
                            'blob_ref' => 'vaulter:'.$blobUuid,
                            'sha256' => hash('sha256', (string) $rawBytes),
                            'size_bytes' => strlen((string) $rawBytes),
                            'encrypted' => true,
                            'scan_status' => 'clean',
                            'legal_hold_id' => '88888888-8888-4888-8888-888888888888',
                            'effective_hold_until' => '2032-01-01T00:00:00Z',
                            'statutory_floor_until' => '2032-01-01T00:00:00Z',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR));
            },
            // Second task fails storage -> worker MUST NOT complete the Rust Host SPI task!
            new Psr7Response(503, ['Content-Type' => 'application/json'], json_encode([
                'code' => 'unavailable',
                'operation_id' => '01950000-0000-7000-8000-00000000a101',
                'correlation_id' => '01950000-0000-7000-8000-00000000c101',
                'retryable' => true,
                'outcome' => 'not_applied',
                'details' => [
                    ['pointer' => '/payload', 'reason' => 'files.scan.scanner_unavailable'],
                ],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $vault = new HttpDocumentVaultClient(
            static fn (): OwnerEndpoint => new OwnerEndpoint('commerce', 'files', 'http://files.internal', str_repeat('a', 32), testing: true),
            $catalog,
            new Client(['handler' => $stack]),
        );

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x44", 32));
        $rustHttp = new Factory;
        $completed = [];
        $renderPayload = [
            'receipt' => [
                'invoiceRef' => 'invoice:ord-100',
                'invoiceNo' => 'INV-2026-0001',
                'obligationRef' => 'debt:ord-100',
                'status' => 'issued',
                'taskId' => 'tsk_render_01',
            ],
            'invoice' => [
                'billingAccountRef' => 'billing_account:'.$accountUuid,
                'invoiceRef' => 'invoice:ord-100',
                'customerRef' => 'school:'.$sellerUuid,
                'lines' => [
                    ['obligationRef' => 'debt:ord-100', 'taxMinor' => '25000', 'snapshot' => ['orderRef' => 'ord-100']],
                ],
                'snapshot' => [
                    'placedAt' => '2026-12-14T10:00:00Z',
                    'billingAccountRef' => 'billing_account:'.$accountUuid,
                    'lines' => [['id' => 'l1', 'component' => 'sub', 'name' => 'Plan', 'quantity' => 1, 'total' => 150000, 'tax' => 25000]],
                ],
            ],
            'obligation' => [
                'billingAccountRef' => 'billing_account:'.$accountUuid,
                'obligationRef' => 'debt:ord-100',
                'customerRef' => 'school:'.$sellerUuid,
                'componentRef' => 'sub',
                'money' => ['currency' => 'RUB', 'minor' => '150000'],
            ],
        ];

        $rustHttp->fake(function ($request) use ($serverPair, &$completed, $renderPayload) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];

            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '70',
                    'tasks' => [
                        [
                            'task_id' => 'tsk_render_ok',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_r1',
                            'authority_epoch' => 4,
                            'payload' => $renderPayload,
                        ],
                        [
                            'task_id' => 'tsk_render_fail_store',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_r2',
                            'authority_epoch' => 4,
                            'payload' => $renderPayload,
                        ],
                    ],
                ]);
            }
            if ($op === 'completeHostTask') {
                $completed[$body['command']['input']['task_id']] = $body['command']['input']['result'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '71',
                    'task_id' => $body['command']['input']['task_id'],
                    'state' => 'completed',
                ]);
            }

            self::fail("Unexpected op {$op}");
        })->preventStrayRequests();

        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            environment: 'test',
            sellerEpochs: [$seller => 4],
            filesActorCredential: 'actor-cred-test-token',
        );

        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
            config: $config,
            renderer: $renderer,
            vault: $vault,
        );

        $stats = $worker->pollOnce($seller);

        // M4: First task succeeded after real render + schema-valid Files store; second failed and was NOT completed.
        self::assertSame(2, $stats['leased']);
        self::assertSame(1, $stats['completed']);
        self::assertSame(1, $stats['failed']);
        self::assertCount(2, $renderedInputs);
        self::assertArrayHasKey('tsk_render_ok', $completed);
        self::assertArrayNotHasKey('tsk_render_fail_store', $completed);

        // Validate exact Files store_immutable request payload against contract schema rules.
        self::assertNotEmpty($history);
        $filesReqBody = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('school', $filesReqBody['scope']['type']);
        self::assertSame($sellerUuid, $filesReqBody['scope']['id']);
        self::assertSame('documents.store_immutable.test', $filesReqBody['scope']['purpose']);

        $storePayload = $filesReqBody['payload'];
        self::assertSame('billing-legal-docs', $storePayload['drive_profile']);
        self::assertSame('/test/2026/invoice', $storePayload['folder_path']);
        self::assertSame('application/pdf', $storePayload['content_type']);
        self::assertSame('invoice', $storePayload['document_category']);
        self::assertSame(2026, $storePayload['reporting_year']);
        self::assertSame('statutory_accounting_402fz', $storePayload['legal_hold']['reason']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $storePayload['expected_sha256']);
        self::assertArrayHasKey('content_base64', $storePayload);
        self::assertArrayNotHasKey('staged_upload_id', $storePayload);

        $decodedPdf = base64_decode($storePayload['content_base64'], true);
        self::assertStringStartsWith('%PDF-', (string) $decodedPdf);
        self::assertSame(hash('sha256', (string) $decodedPdf), $storePayload['expected_sha256']);

        // Validate completion payload includes vaulter_file_ref and Rust legalDocument projection descriptor.
        self::assertSame('vaulter:'.$nodeId.':'.$revisionId.':vaulter:'.$blobUuid, $completed['tsk_render_ok']['vaulter_file_ref']);
        self::assertSame('billing_account:'.$accountUuid, $completed['tsk_render_ok']['legalDocument']['accountRef']);
        self::assertSame('invoice', $completed['tsk_render_ok']['legalDocument']['documentType']);
    }

    public function test_production_fiscalize_invokes_fiscal_driver_and_only_completes_verified_outcomes(): void
    {
        $seller = 'seller:school:11111111-1111-4111-8111-111111111111';
        $calls = [];
        $driver = new class($calls) implements FiscalDriver
        {
            public function __construct(private array &$calls) {}

            public function driverId(): string
            {
                return 'atol';
            }

            public function contractVersion(): string
            {
                return 'atol.v5';
            }

            public function capabilities(): FiscalDriverCapabilities
            {
                return new FiscalDriverCapabilities('atol', 'atol.v5', [FiscalRoute::FiscalDriver], [FiscalCallbackTrustStrategy::HmacSignature]);
            }

            public function registerReceipt(FiscalRegisterRequest $request): FiscalDriverResult
            {
                $this->calls[] = 'register:'.$request->externalId;
                if ($request->externalId === 'ext_unknown') {
                    return new FiscalDriverResult(FiscalDriverOutcomeState::Unknown);
                }

                return new FiscalDriverResult(FiscalDriverOutcomeState::Registered, 'atol-uuid-1', 'FD-998877');
            }

            public function findReceipt(FiscalLookupRequest $request): FiscalDriverResult
            {
                $this->calls[] = 'find:'.$request->providerReceiptId;

                return new FiscalDriverResult(FiscalDriverOutcomeState::Registered, $request->providerReceiptId, 'FD-RECOVERY-1');
            }

            public function verifyCallback(FiscalCallbackEnvelope $envelope, FiscalIntentRecord $intent): FiscalCallbackVerification
            {
                return new FiscalCallbackVerification(false);
            }
        };

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x45", 32));
        $rustHttp = new Factory;
        $completed = [];
        $rustHttp->fake(function ($request) use ($serverPair, &$completed) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];
            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '90',
                    'tasks' => [
                        [
                            'task_id' => 'tsk_fisc_ok',
                            'kind' => 'fiscalize',
                            'lease_token' => 'tok_f1',
                            'authority_epoch' => 4,
                            'payload' => ['external_id' => 'ext_ok', 'operation_ref' => 'pay-1', 'amount_minor' => 150000, 'currency' => 'RUB'],
                        ],
                        [
                            'task_id' => 'tsk_fisc_unknown',
                            'kind' => 'fiscalize',
                            'lease_token' => 'tok_f2',
                            'authority_epoch' => 4,
                            'payload' => ['external_id' => 'ext_unknown', 'operation_ref' => 'pay-2', 'amount_minor' => 150000, 'currency' => 'RUB'],
                        ],
                        [
                            'task_id' => 'tsk_fisc_recover',
                            'kind' => 'fiscalize',
                            'lease_token' => 'tok_f3',
                            'authority_epoch' => 4,
                            'payload' => ['external_id' => 'ext_rec', 'operation_ref' => 'pay-3', 'provider_receipt_id' => 'atol-prev-9', 'amount_minor' => 150000, 'currency' => 'RUB'],
                        ],
                    ],
                ]);
            }
            if ($op === 'completeHostTask') {
                $completed[$body['command']['input']['task_id']] = $body['command']['input']['result'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '91',
                    'task_id' => $body['command']['input']['task_id'],
                    'state' => 'completed',
                ]);
            }
            self::fail("Unexpected op {$op}");
        })->preventStrayRequests();

        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
            config: new EdufyBilliumRustConfig(engine: EdufyBilliumRustConfig::ENGINE_RUST, sellerEpochs: [$seller => 4]),
            fiscalDriver: $driver,
            fiscalContextResolver: fn (string $s, array $p): array => $this->sampleFiscalContext($s, $p),
        );

        $stats = $worker->pollOnce($seller);

        // M5: Real registerReceipt/findReceipt invoked; Unknown outcome NOT acknowledged as complete!
        self::assertSame(['register:ext_ok', 'register:ext_unknown', 'find:atol-prev-9'], $calls);
        self::assertSame(3, $stats['leased']);
        self::assertSame(2, $stats['completed']);
        self::assertSame(1, $stats['failed']);
        self::assertArrayHasKey('tsk_fisc_ok', $completed);
        self::assertSame('atol-uuid-1', $completed['tsk_fisc_ok']['provider_receipt_id']);
        self::assertSame('FD-998877', $completed['tsk_fisc_ok']['fiscal_document_number']);
        self::assertArrayNotHasKey('tsk_fisc_unknown', $completed);
        self::assertArrayHasKey('tsk_fisc_recover', $completed);
        self::assertSame('FD-RECOVERY-1', $completed['tsk_fisc_recover']['fiscal_document_number']);
    }

    public function test_lease_renewal_heartbeat_and_stop_on_lease_expiry_or_loss(): void
    {
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x46", 32));
        $rustHttp = new Factory;
        $heartbeats = [];
        $dispatched = [];
        $completed = [];

        $rustHttp->fake(function ($request) use ($serverPair, &$heartbeats, &$completed) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];

            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '100',
                    'tasks' => [
                        ['task_id' => 'tsk_1', 'kind' => 'dispatch_payment', 'lease_token' => 'tok_1', 'authority_epoch' => 3, 'payload' => ['execution_id' => 'exec:1']],
                        ['task_id' => 'tsk_2', 'kind' => 'dispatch_payment', 'lease_token' => 'tok_2', 'authority_epoch' => 3, 'payload' => ['execution_id' => 'exec:2']],
                        ['task_id' => 'tsk_3', 'kind' => 'dispatch_payment', 'lease_token' => 'tok_3', 'authority_epoch' => 3, 'payload' => ['execution_id' => 'exec:3']],
                    ],
                ]);
            }
            if ($op === 'heartbeatHostTask') {
                $tid = $body['command']['input']['task_id'];
                $heartbeats[] = $tid;

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '101',
                    'task_id' => $tid,
                    'state' => 'leased',
                ]);
            }
            if ($op === 'completeHostTask') {
                $completed[] = $body['command']['input']['task_id'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '102',
                    'task_id' => $body['command']['input']['task_id'],
                    'state' => 'completed',
                ]);
            }
            self::fail("Unexpected op {$op}");
        })->preventStrayRequests();

        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            outgoingEnabled: true,
            sellerEpochs: ['seller:school:A' => 3],
            spiLeaseTtlSeconds: 30,
            spiLeaseRenewMarginSeconds: 10,
        );

        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
            config: $config,
            paymentDispatcher: static function (array $task, string $executionId) use (&$now, &$dispatched): array {
                $dispatched[] = $task['task_id'];
                // Task 1 takes 24s -> leaves only 6s on batch lease (<= 10s renew margin) before Task 2.
                if ($task['task_id'] === 'tsk_1') {
                    $now = 1024.0;
                }
                // Task 2 takes 15s -> batch lease expires at 1030; now=1039 before Task 3!
                if ($task['task_id'] === 'tsk_2') {
                    $now = 1039.0;
                }

                return ['provider' => 'yookassa', 'execution_id' => $executionId, 'external_payment_ref' => 'yk_'.$task['task_id'], 'provider_status' => 'pending'];
            },
            clock: $clock,
        );

        $stats = $worker->pollOnce('seller:school:A');

        // M7: Task 1 ran immediately, Task 2 proactively renewed lease via heartbeatHostTask before dispatch,
        // Task 3 detected expired lease (now=1039 > deadline=1030) and STOPPED before ANY external dispatch!
        self::assertSame(3, $stats['leased']);
        self::assertSame(2, $stats['completed']);
        self::assertSame(1, $stats['lease_lost']);
        self::assertSame(['tsk_1', 'tsk_2'], $dispatched);
        self::assertSame(['tsk_1', 'tsk_2'], $completed);
        self::assertContains('tsk_2', $heartbeats);
        self::assertSame('lease_expired', $stats['tasks'][2]['status']);
    }

    public function test_handles_parked_stale_epoch_on_leased_task_and_on_completion_conflict(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x43", 32));
        $http = new Factory;
        $dispatched = [];

        $http->fake(function ($request) use ($serverPair) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];

            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '60',
                    'tasks' => [
                        [
                            'task_id' => 'tsk_stale_pre',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok_stale_1',
                            'state' => 'parked_stale_epoch',
                            'authority_epoch' => 4,
                            'payload' => ['execution_id' => 'exec:stale:1'],
                        ],
                        [
                            'task_id' => 'tsk_stale_epoch_num',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok_stale_2',
                            'authority_epoch' => 2,
                            'payload' => ['execution_id' => 'exec:stale:2'],
                        ],
                        [
                            'task_id' => 'tsk_stale_on_complete',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_stale_3',
                            'authority_epoch' => 5,
                            'payload' => ['legal_document_ref' => 'doc:3'],
                        ],
                    ],
                ]);
            }

            if ($op === 'completeHostTask') {
                return $this->signedJson(
                    $serverPair,
                    [
                        'code' => 'stale_authority_epoch',
                        'title' => 'Stale authority epoch',
                        'detail' => 'Task parked due to authority epoch bump',
                        'status' => 409,
                    ],
                    status: 409,
                    contentType: 'application/problem+json',
                );
            }

            self::fail("Unexpected operation {$op}");
        })->preventStrayRequests();

        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            outgoingEnabled: true,
            sellerEpochs: ['seller:school:A' => 5],
        );

        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($http, $serverPair)),
            config: $config,
            paymentDispatcher: static function (array $task) use (&$dispatched): array {
                $dispatched[] = $task['task_id'];

                return ['ok' => true];
            },
            documentRenderer: static fn (array $task): array => [
                'vaulter_file_ref' => 'vaulter:doc-3',
                'pdf_sha256' => 'sha256:'.str_repeat('a', 64),
            ],
        );

        $stats = $worker->pollOnce('seller:school:A');

        self::assertSame(3, $stats['leased']);
        self::assertSame(0, $stats['completed']);
        self::assertSame(3, $stats['parked_stale_epoch']);
        self::assertSame([], $dispatched);
        self::assertSame('parked_stale_epoch', $stats['tasks'][0]['status']);
        self::assertSame('parked_stale_epoch', $stats['tasks'][1]['status']);
        self::assertSame('parked_stale_epoch', $stats['tasks'][2]['status']);
    }

    public function test_b2_worker_enters_authenticated_tenant_frame_and_rejects_mismatched_active_frame(): void
    {
        $schoolA = '11111111-1111-4111-8111-111111111111';
        $schoolB = '22222222-2222-4222-8222-222222222222';
        $sellerA = 'seller:school:'.$schoolA;
        $sellerB = 'seller:school:'.$schoolB;

        $runtime = $this->makeTenantRuntime(ContextState::missing());
        $observedStates = [];

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x44", 32));
        $rustHttp = new Factory;
        $rustHttp->fake(function ($request) use ($serverPair, $runtime, &$observedStates) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $state = $runtime->current();
            $observedStates[] = $state->kind.':'.($state->context?->identity?->id ?? 'none');

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '10',
                'tasks' => [],
            ]);
        })->preventStrayRequests();

        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
            config: new EdufyBilliumRustConfig(sellerEpochs: [$sellerA => 1, $sellerB => 1]),
            tenant: $runtime,
        );

        // From missing console state, worker enters authenticated School A frame and restores afterwards.
        $worker->pollOnce($sellerA);
        self::assertSame(['active:'.$schoolA], $observedStates);
        self::assertSame('missing', $runtime->current()->kind);

        // If School A frame is active, polling School B MUST throw DomainException (cross-tenant isolation).
        $runtime->run(
            Selection::tenant(new IsolationIdentity('school', $schoolA), new ProfileRef('laravel-scoped', 1)),
            new Purpose('billing:test'),
            function () use ($worker, $sellerB): void {
                try {
                    $worker->pollOnce($sellerB);
                    self::fail('Expected DomainException on mismatched active tenant frame.');
                } catch (DomainException $e) {
                    self::assertStringContainsString('does not match worker seller', $e->getMessage());
                }
            },
        );
    }

    public function test_b3_production_egress_rejects_missing_acquisition_missing_writer_and_rejecting_writer(): void
    {
        $db = $this->createSqliteDb();
        $seller = 'seller:school:11111111-1111-4111-8111-111111111111';
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-auth-1');
        $execId = BilliumRustPaymentFacade::executionIdFor($acqId, 'pay-auth-1');

        $pspCalled = 0;
        $httpFacadeFactory = new Factory;
        $httpFacadeFactory->fake(function () use (&$pspCalled) {
            $pspCalled++;

            return Factory::response(['id' => 'should_never_happen'], 200);
        })->preventStrayRequests();
        $this->bootMinimalFacades($httpFacadeFactory, $db);

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x45", 32));
        $makeRust = function () use ($serverPair, $acqId, $execId): ExecutionTaskClient {
            $rustHttp = new Factory;
            $rustHttp->fake(function ($request) use ($serverPair, $acqId, $execId) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '20',
                    'tasks' => [[
                        'task_id' => 'tsk_auth_1',
                        'kind' => 'dispatch_payment',
                        'lease_token' => 'tok_1',
                        'authority_epoch' => 1,
                        'payload' => [
                            'provider' => 'yookassa',
                            'operation_kind' => 'charge',
                            'acquisition_id' => $acqId,
                            'operation_ref' => 'pay-auth-1',
                            'execution_id' => $execId,
                            'amount_minor' => 150000,
                            'currency' => 'RUB',
                            'shadow_only' => false,
                        ],
                    ]],
                ]);
            })->preventStrayRequests();

            return new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair));
        };

        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            outgoingEnabled: true,
            returnUrl: 'https://edufy.test/return',
            sellerEpochs: [$seller => 1],
        );
        $authResolver = static fn (): array => ['shopId' => 'shop_1', 'secretKey' => 'sec_1', 'returnUrl' => 'https://edufy.test/return'];

        // Probe 1: Absent local acquisition -> MUST fail closed with 0 PSP HTTP calls!
        $ticketCount = 0;
        $verifyCount = 0;
        $okWriter = $this->issuingWriterAdmission($ticketCount, $verifyCount);
        $workerAbsent = new PullHostSpiWorker(
            execution: $makeRust(),
            config: $config,
            egress: new EdufyDispatchEgress($okWriter),
            merchantAuthResolver: $authResolver,
            db: $db,
            writer: $okWriter,
        );
        $stats1 = $workerAbsent->pollOnce($seller);
        self::assertSame(1, $stats1['failed']);
        self::assertSame(0, $pspCalled);
        self::assertSame(0, $ticketCount);

        // Seed valid local acquisition for probes 2 & 3.
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acqId,
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-auth-1',
            'payment_ref' => 'pay-auth-1',
            'state' => 'admitted',
            'version' => 2,
            'min_required_seq' => 15,
            'execution_id' => $execId,
            'replay_payload' => json_encode([
                'acquisition_id' => $acqId,
                'payment_ref' => 'pay-auth-1',
                'execution_id' => $execId,
                'provider' => 'yookassa',
                'amount_minor' => 150000,
                'currency' => 'RUB',
                'shadow_only' => false,
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        // Probe 2: Rejecting WriterAdmission (rejects every ticket()) -> MUST fail closed with 0 PSP HTTP calls!
        $rejectingWriter = $this->noopWriterAdmission();
        $workerReject = new PullHostSpiWorker(
            execution: $makeRust(),
            config: $config,
            egress: new EdufyDispatchEgress($rejectingWriter),
            merchantAuthResolver: $authResolver,
            db: $db,
            writer: $rejectingWriter,
        );
        $stats2 = $workerReject->pollOnce($seller);
        self::assertSame(1, $stats2['failed']);
        self::assertSame(0, $pspCalled);

        // Probe 3: No WriterAdmission bound -> MUST fail closed with 0 PSP HTTP calls!
        $workerNoWriter = new PullHostSpiWorker(
            execution: $makeRust(),
            config: $config,
            egress: new EdufyDispatchEgress($okWriter),
            merchantAuthResolver: $authResolver,
            db: $db,
            writer: null,
        );
        $stats3 = $workerNoWriter->pollOnce($seller);
        self::assertSame(1, $stats3['failed']);
        self::assertSame(0, $pspCalled);
    }

    public function test_b4_refund_dispatch_rejects_colon_delimited_or_missing_freeze_with_zero_psp_calls(): void
    {
        $db = $this->createSqliteDb();
        $seller = 'seller:school:11111111-1111-4111-8111-111111111111';
        $origAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-orig-b4');
        $refAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'ref-bad-b4');
        $refExecId = BilliumRustPaymentFacade::refundExecutionIdFor($refAcqId, 'ref-bad-b4');

        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $origAcqId,
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-b4',
            'payment_ref' => 'pay-orig-b4',
            'state' => 'succeeded',
            'version' => 4,
            'min_required_seq' => 10,
            'external_payment_ref' => 'yk_orig_b4',
            'replay_payload' => json_encode(['amount_minor' => 150000, 'currency' => 'RUB'], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $refAcqId,
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'acquisition_kind' => 'refund',
            'shadow_only' => 0,
            'order_ref' => 'ord-b4',
            'payment_ref' => 'ref-bad-b4',
            'state' => 'admitted',
            'version' => 2,
            'min_required_seq' => 11,
            'execution_id' => $refExecId,
            'replay_payload' => json_encode([
                'acquisition_id' => $refAcqId,
                'payment_ref' => 'ref-bad-b4',
                'original_payment_ref' => 'pay-orig-b4',
                'original_amount_minor' => 150000,
                'execution_id' => $refExecId,
                'provider' => 'yookassa',
                'amount_minor' => 50000,
                'currency' => 'RUB',
                'shadow_only' => false,
                'freeze_token' => 'frz_bad_1',
                'tariffler_space_id' => 'edufy',
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:01:00+00',
            'updated_at' => '2026-12-14 10:01:00+00',
        ]);
        // Legacy broken colon-delimited string instead of canonical Tariffler JSONB -> MUST BE REJECTED!
        $db->table('trf_grant_freezes')->insert([
            'id' => 'frz_bad_1',
            'space_id' => 'edufy',
            'amount_minor' => '50000',
            'state' => 'frozen',
            'reason' => 'checkout_refund',
            'evidence_ref' => 'edufy:refund:ref-bad-b4',
        ]);

        $pspCalled = 0;
        $httpFacadeFactory = new Factory;
        $httpFacadeFactory->fake(function () use (&$pspCalled) {
            $pspCalled++;

            return Factory::response(['id' => 'never'], 200);
        })->preventStrayRequests();
        $this->bootMinimalFacades($httpFacadeFactory, $db);

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x4b", 32));
        $rustHttp = new Factory;
        $rustHttp->fake(function ($request) use ($serverPair, $refAcqId, $refExecId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '12',
                'tasks' => [[
                    'task_id' => 'tsk_ref_b4',
                    'kind' => 'dispatch_payment',
                    'lease_token' => 'tok_b4',
                    'authority_epoch' => 1,
                    'payload' => [
                        'provider' => 'yookassa',
                        'operation_kind' => 'refund',
                        'acquisition_id' => $refAcqId,
                        'refund_ref' => 'ref-bad-b4',
                        'original_payment_ref' => 'pay-orig-b4',
                        'execution_id' => $refExecId,
                        'amount_minor' => 50000,
                        'currency' => 'RUB',
                        'shadow_only' => false,
                    ],
                ]],
            ]);
        })->preventStrayRequests();

        $ticketCount = 0;
        $verifyCount = 0;
        $writer = $this->issuingWriterAdmission($ticketCount, $verifyCount);
        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
            config: new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                outgoingEnabled: true,
                sellerEpochs: [$seller => 1],
            ),
            egress: new EdufyDispatchEgress($writer),
            merchantAuthResolver: static fn (): array => ['shopId' => 'shop_42', 'secretKey' => 'sec_42'],
            db: $db,
            writer: $writer,
        );

        $stats = $worker->pollOnce($seller);
        self::assertSame(1, $stats['failed']);
        self::assertStringContainsString('JSONB evidence does not match', $stats['tasks'][0]['error']);
        self::assertSame(0, $pspCalled);
    }

    public function test_b5_unverified_provider_amount_mismatch_prohibits_false_financial_success(): void
    {
        $db = $this->createSqliteDb();
        $seller = 'seller:school:11111111-1111-4111-8111-111111111111';
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-mismatch');
        $execId = BilliumRustPaymentFacade::executionIdFor($acqId, 'pay-mismatch');

        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acqId,
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-mm',
            'payment_ref' => 'pay-mismatch',
            'state' => 'admitted',
            'version' => 2,
            'min_required_seq' => 25,
            'invoice_ref' => 'invoice:pay-mismatch',
            'execution_id' => $execId,
            'replay_payload' => json_encode([
                'acquisition_id' => $acqId,
                'payment_ref' => 'pay-mismatch',
                'execution_id' => $execId,
                'provider' => 'yookassa',
                'amount_minor' => 150000,
                'currency' => 'RUB',
                'shadow_only' => false,
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        // Reproduce exact R2 B5 probe: YooKassa reports RUB 0.01 against RUB 1,500.00 acquisition!
        $httpFacadeFactory = new Factory;
        $httpFacadeFactory->fake(static fn () => Factory::response([
            'id' => 'fake',
            'status' => 'succeeded',
            'test' => true,
            'amount' => ['value' => '0.01', 'currency' => 'RUB'],
            'recipient' => ['account_id' => 'shop_42'],
            'metadata' => [
                'operation' => 'pay-mismatch',
                'execution_id' => $execId,
                'seller_ref' => $seller,
                'kind' => 'charge',
            ],
        ], 200))->preventStrayRequests();
        $this->bootMinimalFacades($httpFacadeFactory, $db);

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x46", 32));
        $completeCalled = 0;
        $rustHttp = new Factory;
        $rustHttp->fake(function ($request) use ($serverPair, &$completeCalled, $acqId, $execId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'receipt' => null]);
            }
            if (($body['query'] ?? null) === 'listByCausation') {
                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'receipts' => []]);
            }
            if ($body['command']['operation'] === 'completeHostTask') {
                $completeCalled++;
            }

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '26',
                'tasks' => [[
                    'task_id' => 'tsk_mm_1',
                    'kind' => 'dispatch_payment',
                    'lease_token' => 'tok_mm',
                    'authority_epoch' => 1,
                    'payload' => [
                        'provider' => 'yookassa',
                        'operation_kind' => 'charge',
                        'acquisition_id' => $acqId,
                        'operation_ref' => 'pay-mismatch',
                        'invoice_ref' => 'invoice:pay-mismatch',
                        'execution_id' => $execId,
                        'amount_minor' => 150000,
                        'currency' => 'RUB',
                        'shadow_only' => false,
                    ],
                ]],
            ]);
        })->preventStrayRequests();

        $ticketCount = 0;
        $verifyCount = 0;
        $writer = $this->issuingWriterAdmission($ticketCount, $verifyCount);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            outgoingEnabled: true,
            returnUrl: 'https://edufy.test/return',
            sellerEpochs: [$seller => 1],
        );
        $transport = $this->makeTransport($rustHttp, $serverPair);
        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($transport),
            config: $config,
            egress: new EdufyDispatchEgress($writer),
            merchantAuthResolver: static fn (): array => ['shopId' => 'shop_42', 'secretKey' => 'sec_42', 'returnUrl' => 'https://edufy.test/return'],
            db: $db,
            writer: $writer,
        );

        $stats = $worker->pollOnce($seller);
        self::assertSame(0, $stats['completed']);
        self::assertSame(1, $stats['failed']);
        self::assertSame(0, $completeCalled);
        self::assertStringContainsString('amount/currency mismatch', $stats['tasks'][0]['error']);

        // Acquisition MUST NOT be succeeded, discrepancy MUST be marked, and facade MUST NOT return captured!
        $row = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('admitted', $row->state);
        $disc = $db->table('bil_payment_reconcile_projections')->where('operation_ref', 'pay-mismatch')->first();
        self::assertNotNull($disc);
        self::assertSame(1, (int) $disc->has_open_discrepancy);

        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            sellerResolver: static fn (): array => ['seller_ref' => $seller, 'authority_epoch' => 1],
            db: $db,
        );
        $lookup = $facade->findPaymentByReference('pay-mismatch');
        self::assertSame('pending', $lookup?->status);
        self::assertNull($lookup?->capturedMinor);
    }

    public function test_m2_persists_before_complete_recovers_unknown_acquisition_and_resumes_without_double_charge(): void
    {
        $db = $this->createSqliteDb();
        $seller = 'seller:school:11111111-1111-4111-8111-111111111111';
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-race');
        $execId = BilliumRustPaymentFacade::executionIdFor($acqId, 'pay-race');

        // Step 3 timed out -> local acquisition is in `unknown` with execution_id=NULL!
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acqId,
            'seller_ref' => $seller,
            'authority_epoch' => 2,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-race',
            'payment_ref' => 'pay-race',
            'state' => 'unknown',
            'version' => 3,
            'min_required_seq' => 30,
            'invoice_ref' => 'invoice:pay-race',
            'execution_id' => null,
            'external_payment_ref' => null,
            'confirmation_url' => null,
            'replay_payload' => json_encode([
                'acquisition_id' => $acqId,
                'payment_ref' => 'pay-race',
                'execution_id' => $execId,
                'provider' => 'yookassa',
                'amount_minor' => 150000,
                'currency' => 'RUB',
                'shadow_only' => false,
            ], JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        $pspCalls = 0;
        $httpFacadeFactory = new Factory;
        $httpFacadeFactory->fake(function () use (&$pspCalls, $seller, $execId) {
            $pspCalls++;

            return Factory::response([
                'id' => 'yk_race_1',
                'status' => 'pending',
                'test' => true,
                'amount' => ['value' => '1500.00', 'currency' => 'RUB'],
                'recipient' => ['account_id' => 'shop_42'],
                'metadata' => [
                    'operation' => 'pay-race',
                    'execution_id' => $execId,
                    'seller_ref' => $seller,
                    'kind' => 'charge',
                ],
                'confirmation' => [
                    'type' => 'redirect',
                    'confirmation_url' => 'https://yookassa.ru/checkout/payments/yk_race_1',
                ],
            ], 200);
        })->preventStrayRequests();
        $this->bootMinimalFacades($httpFacadeFactory, $db);

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x47", 32));
        $completeAttempt = 0;
        $rustHttp = new Factory;
        $rustHttp->fake(function ($request) use ($serverPair, &$completeAttempt, $acqId, $execId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];

            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '31',
                    'tasks' => [[
                        'task_id' => 'tsk_race_1',
                        'kind' => 'dispatch_payment',
                        'lease_token' => 'tok_race_'.$completeAttempt,
                        'authority_epoch' => 2,
                        'payload' => [
                            'provider' => 'yookassa',
                            'operation_kind' => 'charge',
                            'acquisition_id' => $acqId,
                            'operation_ref' => 'pay-race',
                            'execution_id' => $execId,
                            'amount_minor' => 150000,
                            'currency' => 'RUB',
                            'shadow_only' => false,
                        ],
                    ]],
                ]);
            }

            if ($op === 'completeHostTask') {
                $completeAttempt++;
                if ($completeAttempt === 1) {
                    // Simulate lease_lost on first completeHostTask AFTER local persist succeeded!
                    return $this->signedJson(
                        $serverPair,
                        ['code' => 'lease_lost', 'title' => 'Lease lost', 'detail' => 'lost', 'status' => 409, 'retryable' => true, 'sameKey' => false],
                        status: 409,
                        contentType: 'application/problem+json',
                    );
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '35',
                    'task_id' => 'tsk_race_1',
                    'state' => 'completed',
                ]);
            }

            self::fail("Unexpected op {$op}");
        })->preventStrayRequests();

        $ticketCount = 0;
        $verifyCount = 0;
        $writer = $this->issuingWriterAdmission($ticketCount, $verifyCount);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            outgoingEnabled: true,
            returnUrl: 'https://edufy.test/return',
            sellerEpochs: [$seller => 2],
        );
        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
            config: $config,
            egress: new EdufyDispatchEgress($writer),
            merchantAuthResolver: static fn (): array => ['shopId' => 'shop_42', 'secretKey' => 'sec_42', 'returnUrl' => 'https://edufy.test/return'],
            db: $db,
            writer: $writer,
        );

        // Attempt 1: unknown -> dispatched persisted BEFORE completeHostTask failed!
        $s1 = $worker->pollOnce($seller);
        self::assertSame(1, $s1['lease_lost']);
        self::assertSame(1, $pspCalls);
        $rowAfter1 = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('dispatched', $rowAfter1->state);
        self::assertSame($execId, $rowAfter1->execution_id);
        self::assertSame('yk_race_1', $rowAfter1->external_payment_ref);
        self::assertSame('https://yookassa.ru/checkout/payments/yk_race_1', $rowAfter1->confirmation_url);

        // Attempt 2 (re-lease): resumes from durable local evidence -> completes Rust task with ZERO second PSP call!
        $s2 = $worker->pollOnce($seller);
        self::assertSame(1, $s2['completed']);
        self::assertSame(1, $pspCalls);
        $rowAfter2 = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame(35, (int) $rowAfter2->min_required_seq);
    }

    public function test_m4_rust_deterministic_pdf_renders_and_uploads_via_real_files_vault_without_legacy_tables(): void
    {
        $db = $this->createSqliteDb();
        $schoolId = '11111111-1111-4111-8111-111111111111';
        $seller = 'seller:school:'.$schoolId;
        $nodeId = '33333333-3333-4333-8333-333333333333';
        $revId = '44444444-4444-4444-8444-444444444444';

        $this->bootMinimalFacades(new Factory, $db);

        $filesRequests = [];
        $mock = new MockHandler([
            function ($request) use (&$filesRequests, $nodeId, $revId) {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $filesRequests[] = $body;
                $rawPdf = base64_decode((string) $body['payload']['content_base64'], true);
                self::assertIsString($rawPdf);
                self::assertStringStartsWith('%PDF-1.4', $rawPdf);

                return new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'operation_id' => $body['operation_id'],
                    'status' => 'done',
                    'revision' => 1,
                    'data' => [
                        'result' => [
                            'drive_id' => '66666666-6666-4666-8666-666666666666',
                            'node_id' => $nodeId,
                            'file_id' => '77777777-7777-4777-8777-777777777777',
                            'revision_id' => $revId,
                            'blob_ref' => 'vaulter:55555555-5555-4555-8555-555555555555',
                            'sha256' => hash('sha256', $rawPdf),
                            'size_bytes' => strlen($rawPdf),
                            'encrypted' => true,
                            'scan_status' => 'clean',
                            'legal_hold_id' => '88888888-8888-4888-8888-888888888888',
                            'effective_hold_until' => '2032-01-01T00:00:00Z',
                            'statutory_floor_until' => '2032-01-01T00:00:00Z',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR));
            },
        ]);
        $guzzle = new Client(['handler' => HandlerStack::create($mock)]);
        $catalog = new ContractCatalog(dirname(__DIR__, 5).'/contracts');
        $vault = new HttpDocumentVaultClient(
            endpoint: static fn (): OwnerEndpoint => new OwnerEndpoint('commerce', 'files', 'http://files.internal', str_repeat('a', 40), testing: true),
            catalog: $catalog,
            transport: $guzzle,
        );

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x48", 32));
        $completedPayload = null;
        $rustHttp = new Factory;
        $rustHttp->fake(function ($request) use ($serverPair, &$completedPayload, $schoolId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if ($body['command']['operation'] === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '70',
                    'tasks' => [[
                        'task_id' => 'tsk_render_rust_1',
                        'kind' => 'render_document',
                        'lease_token' => 'tok_render',
                        'authority_epoch' => 1,
                        'journal_seq' => '70',
                        'payload' => [
                            'receipt' => ['invoiceRef' => 'invoice:pay-pdf-1', 'invoiceNo' => 'INV-2026-001'],
                            'invoice' => [
                                'invoiceRef' => 'invoice:pay-pdf-1',
                                'billingAccountRef' => 'billing_account:'.$schoolId,
                                'lines' => [['obligationRef' => 'debt:pay-pdf-1', 'taxMinor' => '25000']],
                                'snapshot' => [
                                    'placedAt' => '2026-12-14T10:00:00Z',
                                    'sellerSnapshot' => [
                                        'legalName' => 'OOO Edufy School',
                                        'taxId' => '7701234567',
                                        'bankName' => 'PAO Sberbank',
                                        'bik' => '044525225',
                                        'accountNumber' => '40702810900000000001',
                                        'corrAccount' => '30101810400000000225',
                                    ],
                                    'buyerSnapshot' => ['legalName' => 'Ivanov I.I.', 'email' => 'buyer@school.test'],
                                    'lines' => [['id' => 'l1', 'component' => 'subscription.base', 'name' => 'Portal', 'quantity' => 1, 'total' => 150000, 'tax' => 25000]],
                                ],
                            ],
                            'obligation' => [
                                'obligationRef' => 'debt:pay-pdf-1',
                                'billingAccountRef' => 'billing_account:'.$schoolId,
                                'componentRef' => 'subscription.base',
                                'money' => ['currency' => 'RUB', 'minor' => '150000'],
                            ],
                        ],
                    ]],
                ]);
            }
            $completedPayload = $body['command']['input']['result'];

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '71',
                'task_id' => 'tsk_render_rust_1',
                'state' => 'completed',
            ]);
        })->preventStrayRequests();

        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
            config: new EdufyBilliumRustConfig(
                sellerEpochs: [$seller => 1],
                filesActorCredential: 'actor-cred-files-1',
            ),
            renderer: null, // Rust-only deterministic PDF engine (no legacy billium_document_legal needed!)
            vault: $vault,
            db: $db,
        );

        $stats = $worker->pollOnce($seller);
        self::assertSame(1, $stats['completed']);
        self::assertCount(1, $filesRequests);
        self::assertIsArray($completedPayload);
        self::assertSame('vaulter:'.$nodeId.':'.$revId.':vaulter:55555555-5555-4555-8555-555555555555', $completedPayload['vaulter_file_ref']);
        self::assertGreaterThan(1000, $completedPayload['size_bytes']);

        $proj = $db->table('bil_document_projections')->where('seller_ref', $seller)->first();
        self::assertNotNull($proj);
        self::assertSame($completedPayload['vaulter_file_ref'], $proj->vaulter_file_ref);
    }

    public function test_m5_real_atol_fiscal_driver_registers_sale_and_recovers_refund_with_lookup_credentials(): void
    {
        $db = $this->createSqliteDb();
        $schoolId = '11111111-1111-4111-8111-111111111111';
        $seller = 'seller:school:'.$schoolId;
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-atol-1');

        $dir = sys_get_temp_dir().'/edufy_atol_test_'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $authorityKey = str_repeat('k', 40);
        file_put_contents($dir.'/billing.authority.key', $authorityKey);

        $prevDeclared = getenv('EDUFY_WIRE_CREDENTIAL_NAMES');
        $prevSecret = getenv('ATOL_TEST_CREDENTIAL');
        $atolSecret = json_encode([
            'atolLogin' => 'atol_user',
            'atolPassword' => 'atol_pass',
            'atolGroup' => 'group_1',
            'companyEmail' => 'school@edufy.test',
            'paymentAddress' => 'https://edufy.test',
            'sno' => 'usn_income',
        ], JSON_THROW_ON_ERROR);
        putenv('EDUFY_WIRE_CREDENTIAL_NAMES=ATOL_TEST_CREDENTIAL');
        putenv('ATOL_TEST_CREDENTIAL='.$atolSecret);

        try {
            $scope = new ExecutionScope('edufy-test', $seller, 'test', 'checkout');
            $secretRef = new SecretRef('secret://edufy/atol/main');
            $merchantRev = new MerchantRevision(
                revisionRef: 'rev:atol:1',
                scope: $scope,
                merchantAccountRef: 'macc:atol:1',
                providerId: 'atol',
                driverId: 'atol',
                driverContractVersion: 'atol.v5',
                capabilitySnapshotRef: 'cap:atol:1',
                capabilityDigest: hash('sha256', 'atol.v5:macc:atol:1'),
                credentialRef: $secretRef,
                credentialVersionRef: 'v1',
                currencyCodes: ['RUB'],
                digest: hash('sha256', 'rev:atol:1'),
                createdAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                policy: new MerchantRevisionPolicy(new DateTimeImmutable('2026-12-14T10:00:00Z'), null, null, 'atol.v5', 'wh:atol', 'cont:1', 'settle:1', 'mandate:1'),
            );

            $merchants = new readonly class($merchantRev) implements MerchantRegistry
            {
                public function __construct(private MerchantRevision $rev) {}
                public function forAdmission(ExecutionScope $scope, string $revisionRef): MerchantRevision { return $this->rev; }
                public function historical(ExecutionScope $scope, string $operationRef): MerchantRevision { return $this->rev; }
                public function capabilities(string $snapshotRef): CapabilitySnapshot { throw new \LogicException('unused'); }
                public function byRevision(ExecutionScope $scope, string $revisionRef): MerchantRevision { return $this->rev; }
                public function active(ExecutionScope $scope, string $driverId): MerchantRevision { return $this->rev; }
                public function recordRevision(\Billium\Core\Contracts\Runner\TransactionContext $ctx, MerchantRevision $revision, CapabilitySnapshot $capabilities): void { throw new \LogicException('unused'); }
            };

            // M4: Generate the acquisition via the real BilliumRustPaymentFacade (ZERO manual replay injection!).
            $this->bootMinimalFacades(new Factory, $db, [
                'edufy-billing-host.execution.directory' => $dir,
                'edufy-billing-host.execution.fiscal_merchant_revision' => 'rev:atol:1',
            ]);
            $facadeServerPair = sodium_crypto_sign_seed_keypair(str_repeat("\x4b", 32));
            $facadeHttp = new Factory;
            $facadeHttp->fake(function ($request) use ($facadeServerPair) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                $op = $body['command']['operation'] ?? '';

                return $this->signedJson($facadeServerPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => $op === 'dispatchPayment' ? '50' : '48',
                    'receipt' => [
                        'invoiceRef' => 'invoice:pay-atol-1',
                        'execution_id' => $body['command']['input']['execution_id'] ?? null,
                    ],
                ]);
            })->preventStrayRequests();
            $facadeTransport = $this->makeTransport($facadeHttp, $facadeServerPair);
            $config = new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                installationRef: 'edufy-test',
                environment: 'test',
                sellerEpochs: [$seller => 1],
            );
            $facade = new BilliumRustPaymentFacade(
                receivables: new ReceivablesClient($facadeTransport),
                execution: new ExecutionTaskClient($facadeTransport),
                recovery: new ReceiptRecoveryClient($facadeTransport),
                config: $config,
                sellerResolver: static fn (): array => [
                    'seller_ref' => $seller,
                    'authority_epoch' => 1,
                    'billing_account_ref' => 'billing_account:'.$schoolId,
                    'seller_snapshot' => [
                        'legalName' => 'OOO School',
                        'taxId' => '7701234567',
                        'taxRegime' => 'osno',
                    ],
                    'buyer_snapshot' => [
                        'legalName' => 'Parent Buyer',
                        'email' => 'parent@school.test',
                    ],
                ],
                db: $db,
                merchants: $merchants,
            );
            $facade->initiateAcquiringPayment(new CheckoutPaymentRequest(
                paymentReference: 'pay-atol-1',
                orderRef: 'ord-atol-1',
                orderNumber: 'ORD-ATOL-1',
                amountMinor: 122000,
                currency: 'RUB',
                customerRef: 'school:'.$schoolId,
                placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                customerEmail: 'parent@school.test',
                taxMinor: 22000,
                lines: [[
                    'id' => 'line-1',
                    'component' => 'subscription.base',
                    'name' => 'Portal',
                    'quantity' => 1,
                    'total' => 122000,
                    'tax' => 22000,
                ]],
            ));

            // Record durable verified provider execution evidence (as produced by dispatch_payment) on the facade-generated row.
            $generatedRow = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
            self::assertNotNull($generatedRow);
            $generatedReplay = BilliumRustPaymentFacade::decodeReplayPayload($generatedRow->replay_payload);
            self::assertSame('rev:atol:1', $generatedReplay['merchant_revision_ref'] ?? null);
            self::assertSame('macc:atol:1', $generatedReplay['merchant_account_ref'] ?? null);
            self::assertSame(hash('sha256', 'atol.v5:macc:atol:1'), $generatedReplay['capability_digest'] ?? null);
            $generatedReplay['verified_dispatch'] = [
                'external_payment_ref' => 'yk_atol_1',
                'execution_id' => $generatedRow->execution_id,
                'provider_status' => 'succeeded',
                'verified_amount_minor' => 122000,
                'verified_currency' => 'RUB',
            ];
            $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->update([
                'state' => 'succeeded',
                'external_payment_ref' => 'yk_atol_1',
                'replay_payload' => json_encode($generatedReplay, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ]);

            // Write real HMAC-signed dossiers required by EdufyMerchantCredentials for `new` (sale) and `lookup` (refund recovery).
            foreach (['new', 'lookup'] as $purpose) {
                $this->writeSignedDossier($dir, $authorityKey, 'credential', [
                    $merchantRev->scope, $merchantRev->revisionRef, $merchantRev->merchantAccountRef,
                    $merchantRev->credentialVersionRef, $merchantRev->credentialRef->locator, $purpose,
                ], ['expiresAt' => time() + 3600, 'continuityProofRef' => 'proof:'.$purpose]);
                $this->writeSignedDossier($dir, $authorityKey, 'material', [
                    $merchantRev->credentialRef->locator, $merchantRev->merchantAccountRef, $merchantRev->credentialVersionRef,
                    $purpose, 'proof:'.$purpose,
                ], ['expiresAt' => time() + 3600, 'credentialName' => 'ATOL_TEST_CREDENTIAL', 'credentialDigest' => hash('sha256', $atolSecret)]);
            }

            $expectedBinding = new \Billium\Execution\Data\FrozenBinding(
                scope: $scope,
                executionProfile: 'remote-billium',
                businessIntentRef: 'intent:pay-atol-1',
                rootOperationRef: 'pay-atol-1',
                merchantRevisionRef: 'rev:atol:1',
                merchantAccountRef: 'macc:atol:1',
                driverId: 'atol',
                driverContractVersion: 'atol.v5',
                capabilityDigest: hash('sha256', 'atol.v5:macc:atol:1'),
                semanticDigest: (string) $generatedReplay['terms_digest'],
                canonicalizationVersion: 'jcs.v1',
                collectionAuthorizationRef: null,
                sourceContext: 'checkout',
            );
            $this->writeSignedDossier($dir, $authorityKey, 'payment', [$expectedBinding, 'pay-atol-1'], [
                'expiresAt' => time() + 3600,
                'legalDocumentRef' => 'legal:pay-atol-1',
            ]);

            // Also insert an unexecuted `invoiced` acquisition with execution_id=null -> MUST be rejected with 0 ATOL calls (M4)!
            $invoicedAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-invoiced-only');
            $db->table('bil_acquisitions')->insert([
                'acquisition_id' => $invoicedAcqId,
                'seller_ref' => $seller,
                'authority_epoch' => 1,
                'acquisition_kind' => 'acquiring',
                'shadow_only' => 0,
                'order_ref' => 'ord-inv-only',
                'payment_ref' => 'pay-invoiced-only',
                'state' => 'invoiced',
                'version' => 2,
                'min_required_seq' => 20,
                'invoice_ref' => 'invoice:pay-invoiced-only',
                'execution_id' => null,
                'external_payment_ref' => null,
                'replay_payload' => json_encode($generatedReplay, JSON_THROW_ON_ERROR),
                'created_at' => '2026-12-14 10:00:00+00',
                'updated_at' => '2026-12-14 10:00:00+00',
            ]);

            $atolCalls = [];
            $httpFacadeFactory = new Factory;
            $httpFacadeFactory->fake(function ($request) use (&$atolCalls) {
                $atolCalls[] = $request->method().' '.$request->url();
                if (str_ends_with($request->url(), '/getToken')) {
                    return Factory::response(['token' => 'atol-tok-1'], 200);
                }
                if (str_ends_with($request->url(), '/group_1/sell')) {
                    return Factory::response([
                        'uuid' => 'atol-uuid-sale-1',
                        'status' => 'done',
                        'payload' => ['fiscal_document_number' => 987654],
                    ], 200);
                }
                if (str_ends_with($request->url(), '/group_1/report/atol-uuid-ref-1')) {
                    return Factory::response([
                        'uuid' => 'atol-uuid-ref-1',
                        'external_id' => 'ext-ref-1',
                        'status' => 'done',
                        'payload' => ['fiscal_document_number' => 555777],
                    ], 200);
                }
                self::fail('Unexpected ATOL URL: '.$request->url());
            })->preventStrayRequests();
            $this->bootMinimalFacades($httpFacadeFactory, $db, ['edufy-billing-host.execution.directory' => $dir]);

            $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x49", 32));
            $completed = [];
            $rustHttp = new Factory;
            $rustHttp->fake(function ($request) use ($serverPair, &$completed) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '80',
                        'tasks' => [
                            [
                                'task_id' => 'tsk_atol_sale',
                                'kind' => 'fiscalize',
                                'lease_token' => 'tok_a1',
                                'authority_epoch' => 1,
                                'payload' => [
                                    'external_id' => 'ext-sale-1',
                                    'operation_ref' => 'pay-atol-1',
                                    'receipt_kind' => 'sale',
                                    'amount_minor' => 122000,
                                    'currency' => 'RUB',
                                    'merchant_revision_ref' => 'rev:atol:1',
                                ],
                            ],
                            [
                                'task_id' => 'tsk_atol_refund_lookup',
                                'kind' => 'fiscalize',
                                'lease_token' => 'tok_a2',
                                'authority_epoch' => 1,
                                'payload' => [
                                    'external_id' => 'ext-ref-1',
                                    'operation_ref' => 'ref-atol-1',
                                    'root_operation_ref' => 'pay-atol-1',
                                    'receipt_kind' => 'refund',
                                    'provider_receipt_id' => 'atol-uuid-ref-1',
                                    'amount_minor' => 50000,
                                    'currency' => 'RUB',
                                    'merchant_revision_ref' => 'rev:atol:1',
                                ],
                            ],
                            [
                                'task_id' => 'tsk_atol_invoiced_rejected',
                                'kind' => 'fiscalize',
                                'lease_token' => 'tok_a3',
                                'authority_epoch' => 1,
                                'payload' => [
                                    'external_id' => 'ext-inv-only',
                                    'operation_ref' => 'pay-invoiced-only',
                                    'receipt_kind' => 'sale',
                                    'amount_minor' => 122000,
                                    'currency' => 'RUB',
                                    'merchant_revision_ref' => 'rev:atol:1',
                                ],
                            ],
                        ],
                    ]);
                }
                $completed[$body['command']['input']['task_id']] = $body['command']['input']['result'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '81',
                    'task_id' => $body['command']['input']['task_id'],
                    'state' => 'completed',
                ]);
            })->preventStrayRequests();

            $egress = new EdufyDispatchEgress($this->noopWriterAdmission());
            $credentials = new EdufyMerchantCredentials;
            $atolDriver = PullHostSpiWorker::createRustFiscalDriver($egress, $credentials, $config, $db);

            $worker = new PullHostSpiWorker(
                execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
                config: $config,
                egress: $egress,
                fiscalDriver: $atolDriver,
                credentials: $credentials,
                merchants: $merchants,
                db: $db,
            );

            $stats = $worker->pollOnce($seller);
            self::assertSame(2, $stats['completed'], json_encode($stats['tasks']));
            self::assertSame(1, $stats['failed'], 'Invoiced acquisition with null execution_id must be rejected');
            self::assertSame('failed', $stats['tasks'][2]['status']);
            self::assertStringContainsString('Missing fiscal operation', (string) ($stats['tasks'][2]['error'] ?? ''));
            self::assertSame('987654', $completed['tsk_atol_sale']['fiscal_document_number']);
            self::assertSame('555777', $completed['tsk_atol_refund_lookup']['fiscal_document_number']);
            self::assertContains('POST https://testonline.atol.ru/possystem/v5/group_1/sell', $atolCalls);
            self::assertContains('GET https://testonline.atol.ru/possystem/v5/group_1/report/atol-uuid-ref-1', $atolCalls);
            self::assertCount(4, $atolCalls, 'Rejected invoiced acquisition must make zero ATOL HTTP calls');
        } finally {
            $prevDeclared === false ? putenv('EDUFY_WIRE_CREDENTIAL_NAMES') : putenv('EDUFY_WIRE_CREDENTIAL_NAMES='.$prevDeclared);
            $prevSecret === false ? putenv('ATOL_TEST_CREDENTIAL') : putenv('ATOL_TEST_CREDENTIAL='.$prevSecret);
            array_map('unlink', glob($dir.'/*') ?: []);
            @rmdir($dir);
        }
    }

    public function test_m6_renews_when_11s_remaining_uses_pre_heartbeat_deadline_and_aborts_multi_request_on_expiry(): void
    {
        $db = $this->createSqliteDb();
        $schoolId = '11111111-1111-4111-8111-111111111111';
        $seller = 'seller:school:'.$schoolId;
        $this->bootMinimalFacades(new Factory, $db);

        // Part 1: Task starting with 11s remaining on a 30s lease MUST proactively renew BEFORE work!
        $now = 1000.0;
        $events = [];
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x4a", 32));
        $rustHttp1 = new Factory;
        $rustHttp1->fake(function ($request) use ($serverPair, &$now, &$events) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];
            if ($op === 'leaseHostTasks') {
                // Simulate 19s elapsed before task starts -> only 11s remaining (< 20s bounded op window!).
                $now = 1019.0;

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '90',
                    'tasks' => [[
                        'task_id' => 'tsk_11s',
                        'kind' => 'dispatch_payment',
                        'lease_token' => 'tok_11s',
                        'authority_epoch' => 1,
                        'payload' => ['execution_id' => 'ex_p_'.str_repeat('a', 56)],
                    ]],
                ]);
            }
            if ($op === 'heartbeatHostTask') {
                $events[] = 'heartbeat';
                $now += 2.0; // Simulate slow heartbeat response; deadline must anchor to pre-heartbeat time!

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '91',
                    'lease_token' => 'tok_11s_renewed',
                ]);
            }
            $events[] = 'complete';

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '92',
                'task_id' => 'tsk_11s',
                'state' => 'completed',
            ]);
        })->preventStrayRequests();

        $worker1 = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp1, $serverPair)),
            config: new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                outgoingEnabled: true,
                sellerEpochs: [$seller => 1],
                spiLeaseTtlSeconds: 30,
                spiLeaseRenewMarginSeconds: 10,
            ),
            paymentDispatcher: static function () use (&$events): array {
                $events[] = 'dispatch';

                return ['provider' => 'yookassa', 'external_payment_ref' => 'yk_11s', 'provider_status' => 'pending'];
            },
            clock: static function () use (&$now): float {
                return $now;
            },
        );
        $s1 = $worker1->pollOnce($seller);
        self::assertSame(1, $s1['completed']);
        self::assertSame(['heartbeat', 'dispatch', 'complete'], $events);

        // Part 2: Multi-request staged document upload where lease expires DURING upload ->
        // files.documents.store_immutable MUST NEVER be called and task returns lease_expired!
        $now2 = 2000.0;
        $filesCalls = [];
        $stagedId = '55555555-5555-4555-8555-555555555555';
        $mock = new MockHandler([
            function ($request) use (&$filesCalls, $stagedId, $schoolId) {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $filesCalls[] = 'init';

                return new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'operation_id' => $body['operation_id'],
                    'status' => 'done',
                    'revision' => 1,
                    'data' => [
                        'result' => [
                            'staged_upload_id' => $stagedId,
                            'drive_id' => '66666666-6666-4666-8666-666666666666',
                            'upload_chunk_url' => "http://files.internal/internal/v1/document-uploads/{$stagedId}/chunks?tenant=school:{$schoolId}&environment=test",
                            'complete_url' => "http://files.internal/internal/v1/document-uploads/{$stagedId}/complete?tenant=school:{$schoolId}&environment=test",
                            'expires_at' => '2026-12-14T12:00:00Z',
                            'max_bytes' => 524288000,
                        ],
                    ],
                ], JSON_THROW_ON_ERROR));
            },
            function ($request) use (&$filesCalls) {
                $filesCalls[] = 'chunk';
                $len = strlen((string) $request->getBody());

                return new Psr7Response(200, ['Upload-Offset' => (string) $len]);
            },
            function ($request) use (&$filesCalls, &$now2, $stagedId) {
                $filesCalls[] = 'complete_staged';
                // Simulate long upload consuming entire 30s lease!
                $now2 = 2035.0;

                return new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'status' => 'assembled',
                    'staged_upload_id' => $stagedId,
                ], JSON_THROW_ON_ERROR));
            },
            function () use (&$filesCalls) {
                $filesCalls[] = 'store_immutable_MUST_NOT_RUN';

                return new Psr7Response(500);
            },
        ]);
        $vault = new HttpDocumentVaultClient(
            endpoint: static fn (): OwnerEndpoint => new OwnerEndpoint('commerce', 'files', 'http://files.internal', str_repeat('a', 40), testing: true),
            catalog: new ContractCatalog(dirname(__DIR__, 5).'/contracts'),
            transport: new Client(['handler' => HandlerStack::create($mock)]),
        );
        $rustHttp2 = new Factory;
        $rustHttp2->fake(function ($request) use ($serverPair, $schoolId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if ($body['command']['operation'] === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '95',
                    'tasks' => [[
                        'task_id' => 'tsk_staged_exp',
                        'kind' => 'render_document',
                        'lease_token' => 'tok_staged',
                        'authority_epoch' => 1,
                        'payload' => [
                            'force_staged_upload' => true,
                            'receipt' => ['invoiceRef' => 'invoice:pay-staged', 'invoiceNo' => 'INV-95'],
                            'invoice' => ['invoiceRef' => 'invoice:pay-staged', 'billingAccountRef' => 'billing_account:'.$schoolId],
                            'obligation' => ['obligationRef' => 'debt:pay-staged', 'billingAccountRef' => 'billing_account:'.$schoolId, 'money' => ['currency' => 'RUB', 'minor' => '150000']],
                        ],
                    ]],
                ]);
            }
            self::fail('Should not heartbeat or complete after lease expired: '.$body['command']['operation']);
        })->preventStrayRequests();

        $worker2 = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp2, $serverPair)),
            config: new EdufyBilliumRustConfig(
                sellerEpochs: [$seller => 1],
                spiLeaseTtlSeconds: 30,
                filesActorCredential: 'actor-cred-files-1',
            ),
            vault: $vault,
            clock: static function () use (&$now2): float {
                return $now2;
            },
        );
        $s2 = $worker2->pollOnce($seller);
        self::assertSame(0, $s2['completed']);
        self::assertSame(1, $s2['lease_lost']);
        self::assertSame('lease_expired', $s2['tasks'][0]['status']);
        self::assertSame(['init', 'chunk', 'complete_staged'], $filesCalls);
    }

    public function test_b2_production_merchant_registry_and_tx0_caller_preparation_across_central_and_school_sellers(): void
    {
        $db = $this->createSqliteDb();
        $pdo = $db->getPdo();
        // Register PostgreSQL's set_config() on SQLite so real RlsSessionContext::apply() and ExecutionTables::withScope() execute!
        $pdo->sqliteCreateFunction('set_config', static fn (string $k, string $v, mixed $local): string => $v, 3);
        $schema = \Billium\Core\Database\BilliumSchema::DEFAULT_NAME;
        $pdo->exec("ATTACH DATABASE ':memory:' AS {$schema}");
        $pdo->exec(<<<SQL
            CREATE TABLE {$schema}.billium_execution_merchant_revision (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                installation_ref TEXT NOT NULL,
                seller_ref TEXT NOT NULL,
                environment TEXT NOT NULL,
                revision_ref TEXT NOT NULL,
                merchant_account_ref TEXT NOT NULL,
                provider_id TEXT NOT NULL,
                driver_id TEXT NOT NULL,
                driver_contract_version TEXT NOT NULL,
                capability_snapshot_ref TEXT NOT NULL,
                capability_digest TEXT NOT NULL,
                credential_ref TEXT NOT NULL,
                credential_version_ref TEXT NOT NULL,
                currency_codes TEXT NOT NULL,
                digest TEXT NOT NULL,
                created_at TEXT NOT NULL,
                valid_from TEXT NOT NULL,
                valid_until TEXT,
                predecessor_ref TEXT,
                api_profile_version TEXT NOT NULL,
                webhook_route_ref TEXT NOT NULL,
                continuity_evidence_ref TEXT NOT NULL,
                settlement_account_ref TEXT NOT NULL,
                mandate_namespace_ref TEXT NOT NULL
            );
            CREATE TABLE {$schema}.billium_execution_merchant_lifecycle_event (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                installation_ref TEXT NOT NULL,
                seller_ref TEXT NOT NULL,
                environment TEXT NOT NULL,
                revision_ref TEXT NOT NULL,
                purpose TEXT NOT NULL,
                action TEXT NOT NULL,
                effective_at TEXT NOT NULL
            );
            CREATE TABLE {$schema}.billium_execution_capability_snapshot (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                installation_ref TEXT NOT NULL,
                seller_ref TEXT NOT NULL,
                environment TEXT NOT NULL,
                snapshot_ref TEXT NOT NULL,
                merchant_account_ref TEXT NOT NULL,
                driver_id TEXT NOT NULL,
                driver_contract_version TEXT NOT NULL,
                capability_version TEXT NOT NULL,
                evidence_mode TEXT NOT NULL,
                body TEXT NOT NULL,
                digest TEXT NOT NULL,
                qualification_mode TEXT NOT NULL,
                qualification_evidence_ref TEXT NOT NULL,
                created_at TEXT NOT NULL
            );
            SQL);

        $schoolA = '11111111-1111-4111-8111-111111111111';
        $schoolB = '22222222-2222-4222-8222-222222222222';
        $sellers = [
            'seller:edufy_platform' => 'rev:platform:1',
            'seller:school:'.$schoolA => 'rev:schoolA:1',
            'seller:school:'.$schoolB => 'rev:schoolB:1',
        ];

        foreach ($sellers as $sellerRef => $revRef) {
            $accRef = 'macc:'.$sellerRef;
            $capRef = 'cap:'.$sellerRef;
            $capDigest = hash('sha256', 'yookassa.v1:'.$accRef);
            $pdo->prepare(<<<SQL
                INSERT INTO {$schema}.billium_execution_merchant_revision (
                    installation_ref, seller_ref, environment, revision_ref, merchant_account_ref,
                    provider_id, driver_id, driver_contract_version, capability_snapshot_ref,
                    capability_digest, credential_ref, credential_version_ref, currency_codes, digest,
                    created_at, valid_from, valid_until, predecessor_ref, api_profile_version,
                    webhook_route_ref, continuity_evidence_ref, settlement_account_ref, mandate_namespace_ref
                ) VALUES (
                    'edufy-test', ?, 'test', ?, ?, 'yookassa', 'yookassa', 'yookassa.v1', ?, ?,
                    'secret://edufy/yk', 'v1', '["RUB"]', ?, '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z',
                    NULL, NULL, 'yookassa.v1', 'wh:1', 'cont:1', 'settle:1', 'mandate:1'
                )
                SQL)->execute([$sellerRef, $revRef, $accRef, $capRef, $capDigest, hash('sha256', $revRef)]);

            $pdo->prepare(<<<SQL
                INSERT INTO {$schema}.billium_execution_merchant_lifecycle_event (
                    installation_ref, seller_ref, environment, revision_ref, purpose, action, effective_at
                ) VALUES ('edufy-test', ?, 'test', ?, 'new', 'enable_new', '2026-01-01T00:00:00Z')
                SQL)->execute([$sellerRef, $revRef]);
        }

        // Set up real DatabaseManager + real ExecutionTables + real DatabaseMerchantRegistry + real EdufyCallerContext + CheckoutFinancialCaller!
        $this->bootMinimalFacades(new Factory, $db, [
            'billium.installation_ref' => 'edufy-test',
            'billium.connection' => 'commerce',
            'billium.schema' => $schema,
            'edufy-billing-host.environment' => 'test',
            'edufy-billing-host.default_seller_ref' => 'seller:edufy_platform',
            'edufy-billing-host.financial_session_authority.actor_ref' => 'worker:spi',
        ]);

        // Verify default central seller alignment with edufy-billing-host.default_seller_ref (B2).
        $defaultConfig = EdufyBilliumRustConfig::fromConfig([]);
        self::assertSame('seller:edufy_platform', $defaultConfig->defaultSellerRef);

        $runtime = $this->makeTenantRuntime(ContextState::missing());
        $txLevelsObserved = [];
        $authenticatedSellers = [];
        $callerContext = null;

        $financialCaller = new CheckoutFinancialCaller(
            $runtime,
            callerResolver: static function () use (&$callerContext): \Billium\Core\Data\Runtime\Caller {
                return $callerContext->current();
            },
        );

        // Production-faithful CallerContext that reuses CheckoutFinancialCaller::prepared($frame)
        // AND enforces the exact FinancialSessionAuthorityClient Tx0 guard on uncached acquisition!
        $callerContext = new class($runtime, $financialCaller, $db, $txLevelsObserved, $authenticatedSellers) implements CallerContext
        {
            /**
             * @param list<int> $txLevels
             * @param list<string> $sellers
             */
            public function __construct(
                private TenantRuntime $tenant,
                private CheckoutFinancialCaller $checkout,
                private SQLiteConnection $db,
                private array &$txLevels,
                private array &$sellers,
            ) {}

            public function current(): \Billium\Core\Data\Runtime\Caller
            {
                $state = $this->tenant->current();
                $prepared = $this->checkout->prepared($state);
                if ($prepared !== null) {
                    return $prepared;
                }

                // Exact production FinancialSessionAuthorityClient::read() Tx0 invariant!
                $level = $this->db->transactionLevel();
                $this->txLevels[] = $level;
                if ($level !== 0 || $this->db->getRawPdo()->inTransaction()) {
                    throw new \LogicException('Financial evidence acquisition requires Tx0');
                }

                $seller = match ($state->kind) {
                    'active' => 'seller:'.$state->context->identity->namespace.':'.$state->context->identity->id,
                    'central' => 'seller:edufy_platform',
                    default => throw new \Tenant\Exceptions\Context\ScopeRequired,
                };
                $this->sellers[] = $seller;

                return new \Billium\Core\Data\Runtime\Caller(
                    $seller,
                    'test',
                    'edufy-test',
                    'worker:spi',
                    ['remote-billium', 'standalone-billium'],
                    ['checkout'],
                    ['execution.dispatch'],
                );
            }
        };

        $dbManager = new class($db) extends \Illuminate\Database\DatabaseManager
        {
            public function __construct(private SQLiteConnection $conn) {}

            public function connection($name = null): \Illuminate\Database\Connection
            {
                return $this->conn;
            }

            public function getConnections(): array
            {
                return ['commerce' => $this->conn];
            }
        };

        $runner = new class implements OperationRunner
        {
            public function run(OperationSpec $spec, Closure $body): StoredOutcome
            {
                throw new \LogicException('unused');
            }

            public function assertCurrent(TransactionContext $context, ?string $moduleId = null): void {}
        };
        $admission = new class implements \Billium\Core\Contracts\Runtime\FinancialSessionAdmission
        {
            public function currentToken(string $installationRef): ?\Billium\Core\Data\Runtime\FinancialAdmissionToken
            {
                return null;
            }
        };
        $options = new BilliumOptions(connection: 'commerce', schema: $schema);
        $execStore = new DatabaseExecutionStore($dbManager, $runner, $callerContext, $options, $admission);
        $registry = new DatabaseMerchantRegistry($execStore, $dbManager, $runner, $callerContext, $options);

        // 1. Prove that WITHOUT CheckoutFinancialCaller preparation (entering TenantRuntime directly),
        // DatabaseMerchantRegistry::forAdmission() fails inside ExecutionTables::withScope() at Tx1!
        try {
            $runtime->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('billing:unprepared'), static function () use ($registry): void {
                $registry->forAdmission(new ExecutionScope('edufy-test', 'seller:edufy_platform', 'test', 'checkout'), 'rev:platform:1');
            });
            self::fail('Expected Tx0 violation without CheckoutFinancialCaller preparation.');
        } catch (\LogicException $e) {
            self::assertSame('Financial evidence acquisition requires Tx0', $e->getMessage());
        }

        // 2. Now reset trackers and execute central + consecutive school sellers THROUGH PullHostSpiWorker
        // wired with CheckoutFinancialCaller and the REAL DatabaseMerchantRegistry!
        $txLevelsObserved = [];
        $authenticatedSellers = [];
        $resolvedAccounts = [];

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x4c", 32));
        $rustHttp = new Factory;
        $rustHttp->fake(function ($request) use ($serverPair, $sellers) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $sellerRef = $envelope['seller_ref'];
            if ($body['command']['operation'] === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $sellerRef,
                    'journal_seq' => '100',
                    'tasks' => [[
                        'task_id' => 'tsk_b2_'.md5($sellerRef),
                        'kind' => 'dispatch_payment',
                        'lease_token' => 'tok_b2',
                        'authority_epoch' => 1,
                        'payload' => [
                            'seller_ref' => $sellerRef,
                            'execution_id' => 'ex_p_'.substr(hash('sha256', $sellerRef), 0, 56),
                            'merchant_revision_ref' => $sellers[$sellerRef],
                        ],
                    ]],
                ]);
            }

            return $this->signedJson($serverPair, [
                'seller_ref' => $sellerRef,
                'journal_seq' => '101',
                'task_id' => $body['command']['input']['task_id'],
                'state' => 'completed',
            ]);
        })->preventStrayRequests();

        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
            config: new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                installationRef: 'edufy-test',
                environment: 'test',
                outgoingEnabled: true,
                sellerEpochs: [
                    'seller:edufy_platform' => 1,
                    'seller:school:'.$schoolA => 1,
                    'seller:school:'.$schoolB => 1,
                ],
            ),
            paymentDispatcher: static function (array $task) use ($registry, &$resolvedAccounts): array {
                $payload = $task['payload'] ?? [];
                $sellerRef = (string) ($payload['seller_ref'] ?? '');
                $rev = $registry->forAdmission(
                    new ExecutionScope('edufy-test', $sellerRef, 'test', 'checkout'),
                    (string) ($payload['merchant_revision_ref'] ?? ''),
                );
                $resolvedAccounts[$sellerRef] = $rev->merchantAccountRef;

                return ['provider' => 'yookassa', 'external_payment_ref' => 'yk_'.$rev->merchantAccountRef, 'provider_status' => 'pending'];
            },
            merchants: $registry,
            db: $db,
            tenant: $runtime,
            financialCaller: $financialCaller,
        );

        foreach (array_keys($sellers) as $sellerRef) {
            // Exercise PullHostSpiWorker::pollOnce() directly without an outer frame so runInSellerFrame()
            // enters the seller frame AND prepares the Tx0 financial caller before real DatabaseMerchantRegistry::forAdmission()!
            $stats = $worker->pollOnce($sellerRef);
            self::assertSame(1, $stats['completed'], json_encode($stats['tasks']));
        }

        // Evidence acquisition occurred STRICTLY at Tx0 — NEVER at Tx1+!
        self::assertSame([0, 0, 0], $txLevelsObserved);
        self::assertSame(array_keys($sellers), $authenticatedSellers);
        self::assertSame([
            'seller:edufy_platform' => 'macc:seller:edufy_platform',
            'seller:school:'.$schoolA => 'macc:seller:school:'.$schoolA,
            'seller:school:'.$schoolB => 'macc:seller:school:'.$schoolB,
        ], $resolvedAccounts);
    }

    public function test_m2_central_b2b_invoice_renders_pdf_with_platform_seller_and_completes_files_custody(): void
    {
        $db = $this->createSqliteDb();
        $platformUuid = '99999999-9999-4999-8999-999999999999';
        $schoolUuid = '11111111-1111-4111-8111-111111111111';

        // Seed verified platform_seller and buyer school profiles in Commerce DB.
        $db->table('bil_legal_entities')->insert([
            [
                'id' => 'le-platform',
                'owner_type' => 'platform_seller',
                'owner_id' => $platformUuid,
                'status' => 'verified',
                'legal_name' => 'OOO Edufy Platform',
                'legal_address' => 'Moscow, Tverskaya 1',
                'inn' => '7709998887',
                'kpp' => '770901001',
                'tax_regime' => 'osno',
            ],
            [
                'id' => 'le-school',
                'owner_type' => 'school',
                'owner_id' => $schoolUuid,
                'status' => 'verified',
                'legal_name' => 'MBOU School #42',
                'legal_address' => 'Moscow, Lenina 10',
                'inn' => '7701234567',
                'kpp' => '770101001',
                'tax_regime' => 'osno',
            ],
        ]);
        $db->table('bil_billing_profiles')->insert([
            [
                'id' => 'bp-platform',
                'legal_entity_id' => 'le-platform',
                'billium_account_ref' => 'acct:platform_seller:'.$platformUuid,
                'bank_name' => 'AO Alfa-Bank',
                'bik' => '044525225',
                'account_number' => '40702810900000000001',
                'corr_account_number' => '30101810200000000593',
                'contact_email' => 'billing@edufy.test',
                'is_default' => 1,
                'archived_at' => null,
            ],
            [
                'id' => 'bp-school',
                'legal_entity_id' => 'le-school',
                'billium_account_ref' => 'billing_account:'.$schoolUuid,
                'bank_name' => 'PAO Sberbank',
                'bik' => '044525225',
                'account_number' => '40702810900000000002',
                'corr_account_number' => '30101810400000000225',
                'contact_email' => 'finance@school42.test',
                'is_default' => 1,
                'archived_at' => null,
            ],
        ]);

        $this->bootMinimalFacades(new Factory, $db);

        // Step 1: Issue central B2B invoice via BilliumRustPaymentFacade under central TenantRuntime frame.
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x4d", 32));
        $capturedInvoiceInput = null;
        $rustHttp = new Factory;
        $completedResult = null;
        $rustHttp->fake(function ($request) use ($serverPair, &$capturedInvoiceInput, &$completedResult, $schoolUuid) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? '';
            if ($op === 'issueInvoiceForObligation') {
                $capturedInvoiceInput = $body['command']['input'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '75',
                    'receipt' => ['invoiceRef' => 'invoice:b2b-central-pdf', 'invoiceNo' => 'INV-C-75', 'status' => 'issued'],
                ]);
            }
            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '76',
                    'tasks' => [[
                        'task_id' => 'tsk_central_pdf',
                        'kind' => 'render_document',
                        'lease_token' => 'tok_cpdf',
                        'authority_epoch' => 1,
                        'journal_seq' => '76',
                        'payload' => [
                            'receipt' => ['invoiceRef' => 'invoice:b2b-central-pdf', 'invoiceNo' => 'INV-C-75'],
                            'invoice' => $capturedInvoiceInput['createInvoice'],
                            'obligation' => $capturedInvoiceInput['recordObligation'],
                        ],
                    ]],
                ]);
            }
            $completedResult = $body['command']['input']['result'];

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '77',
                'task_id' => 'tsk_central_pdf',
                'state' => 'completed',
            ]);
        })->preventStrayRequests();

        $runtime = $this->makeTenantRuntime(ContextState::missing());
        $transport = $this->makeTransport($rustHttp, $serverPair);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            sellerEpochs: ['seller:edufy_platform' => 1],
            filesActorCredential: 'actor-cred-central-1',
        );
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: $config,
            tenant: $runtime,
            db: $db,
        );

        $runtime->run(
            Selection::central(new ProfileRef('laravel-scoped', 1)),
            new Purpose('billing:test'),
            static fn () => $facade->issueB2bInvoice(new CheckoutPaymentRequest(
                paymentReference: 'b2b-central-pdf',
                orderRef: 'ord-b2b-central-pdf',
                orderNumber: 'ORD-C-75',
                amountMinor: 122000,
                currency: 'RUB',
                customerRef: 'school:'.$schoolUuid,
                placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                customerEmail: 'finance@school42.test',
                taxMinor: 22000,
                lines: [[
                    'id' => 'line-1',
                    'component' => 'subscription.base',
                    'name' => 'School Portal License',
                    'quantity' => 1,
                    'total' => 122000,
                    'tax' => 22000,
                ]],
            )),
        );

        // Step 2: Render & store immutable PDF through the real HttpDocumentVaultClient for seller:edufy_platform!
        $filesRequests = [];
        $nodeId = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
        $revId = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
        $mock = new MockHandler([
            function ($request) use (&$filesRequests, $nodeId, $revId) {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $filesRequests[] = $body;
                $rawPdf = base64_decode((string) ($body['payload']['content_base64'] ?? ''), true);
                self::assertIsString($rawPdf);
                self::assertStringStartsWith('%PDF-', $rawPdf);

                return new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'operation_id' => $body['operation_id'],
                    'status' => 'done',
                    'revision' => 1,
                    'data' => [
                        'result' => [
                            'drive_id' => '66666666-6666-4666-8666-666666666666',
                            'node_id' => $nodeId,
                            'file_id' => '77777777-7777-4777-8777-777777777777',
                            'revision_id' => $revId,
                            'blob_ref' => 'vaulter:55555555-5555-4555-8555-555555555555',
                            'sha256' => hash('sha256', $rawPdf),
                            'size_bytes' => strlen($rawPdf),
                            'encrypted' => true,
                            'scan_status' => 'clean',
                            'legal_hold_id' => '88888888-8888-4888-8888-888888888888',
                            'effective_hold_until' => '2032-01-01T00:00:00Z',
                            'statutory_floor_until' => '2032-01-01T00:00:00Z',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR));
            },
        ]);
        $vault = new HttpDocumentVaultClient(
            endpoint: static fn (): OwnerEndpoint => new OwnerEndpoint('commerce', 'files', 'http://files.internal', str_repeat('a', 40), testing: true),
            catalog: new ContractCatalog(dirname(__DIR__, 5).'/contracts'),
            transport: new Client(['handler' => HandlerStack::create($mock)]),
        );

        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($transport),
            config: $config,
            vault: $vault,
            db: $db,
            tenant: $runtime,
        );

        $stats = $worker->pollOnce('seller:edufy_platform');
        self::assertSame(1, $stats['completed'], json_encode($stats['tasks']));
        self::assertCount(1, $filesRequests);
        self::assertSame('school', $filesRequests[0]['scope']['type']);
        self::assertSame($schoolUuid, $filesRequests[0]['scope']['id']);
        self::assertSame('seller:edufy_platform', $filesRequests[0]['payload']['properties']['seller_ref']);
        self::assertSame('vaulter:'.$nodeId.':'.$revId.':vaulter:55555555-5555-4555-8555-555555555555', $completedResult['vaulter_file_ref']);

        $proj = $db->table('bil_document_projections')->where('seller_ref', 'seller:edufy_platform')->first();
        self::assertNotNull($proj);
        self::assertSame('rendered', $proj->status);
    }

    public function test_m5_rejects_short_renewed_lease_and_enforces_lease_between_atol_and_files_requests(): void
    {
        $db = $this->createSqliteDb();
        $schoolId = '11111111-1111-4111-8111-111111111111';
        $seller = 'seller:school:'.$schoolId;
        $this->bootMinimalFacades(new Factory, $db);
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x4e", 32));

        // Probe 1: Five-second lease TTL with 20 seconds required -> MUST reject renewed 5s lease as lease_expired!
        $now1 = 3000.0;
        $dispatched = false;
        $rustHttp1 = new Factory;
        $rustHttp1->fake(function ($request) use ($serverPair) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];
            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '110',
                    'tasks' => [[
                        'task_id' => 'tsk_short_ttl',
                        'kind' => 'dispatch_payment',
                        'lease_token' => 'tok_short',
                        'authority_epoch' => 1,
                        'payload' => ['execution_id' => 'ex_p_'.str_repeat('b', 56)],
                    ]],
                ]);
            }
            if ($op === 'heartbeatHostTask') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '111',
                    'lease_token' => 'tok_short_2',
                ]);
            }
            self::fail('completeHostTask MUST NOT run when renewed 5s TTL cannot cover 20s budget');
        })->preventStrayRequests();

        $worker1 = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp1, $serverPair)),
            config: new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                outgoingEnabled: true,
                sellerEpochs: [$seller => 1],
                spiLeaseTtlSeconds: 5,
                spiLeaseRenewMarginSeconds: 10,
            ),
            paymentDispatcher: static function () use (&$dispatched): array {
                $dispatched = true;

                return [];
            },
            clock: static function () use (&$now1): float {
                return $now1;
            },
        );
        $s1 = $worker1->pollOnce($seller);
        self::assertFalse($dispatched, 'External dispatch MUST NOT execute when renewed 5s lease < 20s required budget');
        self::assertSame(1, $s1['lease_lost']);
        self::assertSame('lease_expired', $s1['tasks'][0]['status']);

        // Probe 2: Lease expires during Files staged upload `uploads.init` -> ZERO chunk PATCH or complete requests!
        $now2 = 4000.0;
        $filesCalls2 = [];
        $stagedId = '77777777-7777-4777-8777-777777777777';
        $mock2 = new MockHandler([
            function ($request) use (&$filesCalls2, &$now2, $stagedId, $schoolId) {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $filesCalls2[] = 'init';
                // Lease expires during uploads.init!
                $now2 = 4035.0;

                return new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'operation_id' => $body['operation_id'],
                    'status' => 'done',
                    'revision' => 1,
                    'data' => [
                        'result' => [
                            'staged_upload_id' => $stagedId,
                            'drive_id' => '66666666-6666-4666-8666-666666666666',
                            'upload_chunk_url' => "http://files.internal/internal/v1/document-uploads/{$stagedId}/chunks?tenant=school:{$schoolId}&environment=test",
                            'complete_url' => "http://files.internal/internal/v1/document-uploads/{$stagedId}/complete?tenant=school:{$schoolId}&environment=test",
                            'expires_at' => '2026-12-14T12:00:00Z',
                            'max_bytes' => 524288000,
                        ],
                    ],
                ], JSON_THROW_ON_ERROR));
            },
            function () use (&$filesCalls2) {
                $filesCalls2[] = 'chunk_MUST_NOT_RUN';

                return new Psr7Response(500);
            },
        ]);
        $vault2 = new HttpDocumentVaultClient(
            endpoint: static fn (): OwnerEndpoint => new OwnerEndpoint('commerce', 'files', 'http://files.internal', str_repeat('a', 40), testing: true),
            catalog: new ContractCatalog(dirname(__DIR__, 5).'/contracts'),
            transport: new Client(['handler' => HandlerStack::create($mock2)]),
        );
        $rustHttp2 = new Factory;
        $rustHttp2->fake(function ($request) use ($serverPair, $schoolId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if ($body['command']['operation'] === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '115',
                    'tasks' => [[
                        'task_id' => 'tsk_init_exp',
                        'kind' => 'render_document',
                        'lease_token' => 'tok_init',
                        'authority_epoch' => 1,
                        'payload' => [
                            'force_staged_upload' => true,
                            'receipt' => ['invoiceRef' => 'invoice:pay-init-exp', 'invoiceNo' => 'INV-115'],
                            'invoice' => ['invoiceRef' => 'invoice:pay-init-exp', 'billingAccountRef' => 'billing_account:'.$schoolId],
                            'obligation' => ['obligationRef' => 'debt:pay-init-exp', 'billingAccountRef' => 'billing_account:'.$schoolId, 'money' => ['currency' => 'RUB', 'minor' => '150000']],
                        ],
                    ]],
                ]);
            }
            self::fail('Should not heartbeat or complete after lease expired during init');
        })->preventStrayRequests();

        $worker2 = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($rustHttp2, $serverPair)),
            config: new EdufyBilliumRustConfig(
                sellerEpochs: [$seller => 1],
                spiLeaseTtlSeconds: 30,
                filesActorCredential: 'actor-cred-files-2',
            ),
            vault: $vault2,
            clock: static function () use (&$now2): float {
                return $now2;
            },
        );
        $s2 = $worker2->pollOnce($seller);
        self::assertSame(1, $s2['lease_lost']);
        self::assertSame('lease_expired', $s2['tasks'][0]['status']);
        self::assertSame(['init'], $filesCalls2, 'Chunk and staged completion MUST NOT run after lease expires during init');

        // Probe 3: Lease drops below 20s during ATOL `getToken` (14s elapsed) and heartbeat only grants 2.5s ->
        // ATOL `POST /sell` MUST NEVER execute and task returns `lease_expired`!
        $dir = sys_get_temp_dir().'/edufy_atol_lease_'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $authorityKey = str_repeat('m', 40);
        file_put_contents($dir.'/billing.authority.key', $authorityKey);
        $prevDeclared = getenv('EDUFY_WIRE_CREDENTIAL_NAMES');
        $prevSecret = getenv('ATOL_LEASE_CREDENTIAL');
        $atolSecret = json_encode([
            'atolLogin' => 'atol_u',
            'atolPassword' => 'atol_p',
            'atolGroup' => 'grp_lease',
            'companyEmail' => 'school@edufy.test',
            'paymentAddress' => 'https://edufy.test',
            'sno' => 'osn',
        ], JSON_THROW_ON_ERROR);
        putenv('EDUFY_WIRE_CREDENTIAL_NAMES=ATOL_LEASE_CREDENTIAL');
        putenv('ATOL_LEASE_CREDENTIAL='.$atolSecret);

        try {
            $scope = new ExecutionScope('edufy-test', $seller, 'test', 'checkout');
            $secretRef = new SecretRef('secret://edufy/atol/lease');
            $merchantRev = new MerchantRevision(
                revisionRef: 'rev:atol:lease',
                scope: $scope,
                merchantAccountRef: 'macc:atol:lease',
                providerId: 'atol',
                driverId: 'atol',
                driverContractVersion: 'atol.v5',
                capabilitySnapshotRef: 'cap:atol:lease',
                capabilityDigest: hash('sha256', 'atol.v5:macc:atol:lease'),
                credentialRef: $secretRef,
                credentialVersionRef: 'v1',
                currencyCodes: ['RUB'],
                digest: hash('sha256', 'rev:atol:lease'),
                createdAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                policy: new MerchantRevisionPolicy(new DateTimeImmutable('2026-12-14T10:00:00Z'), null, null, 'atol.v5', 'wh:atol', 'cont:1', 'settle:1', 'mandate:1'),
            );
            $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-atol-lease');
            $execId = BilliumRustPaymentFacade::executionIdFor($acqId, 'pay-atol-lease');
            $termsDigest = 'sha256:'.hash('sha256', 'terms:pay-atol-lease');
            $db->table('bil_acquisitions')->insert([
                'acquisition_id' => $acqId,
                'seller_ref' => $seller,
                'authority_epoch' => 1,
                'acquisition_kind' => 'acquiring',
                'shadow_only' => 0,
                'order_ref' => 'ord-atol-lease',
                'payment_ref' => 'pay-atol-lease',
                'state' => 'succeeded',
                'version' => 4,
                'min_required_seq' => 50,
                'invoice_ref' => 'invoice:pay-atol-lease',
                'execution_id' => $execId,
                'external_payment_ref' => 'yk_lease_1',
                'replay_payload' => json_encode([
                    'acquisition_id' => $acqId,
                    'payment_ref' => 'pay-atol-lease',
                    'invoice_ref' => 'invoice:pay-atol-lease',
                    'legal_document_ref' => 'legal:pay-atol-lease',
                    'intent_ref' => 'intent:pay-atol-lease',
                    'merchant_revision_ref' => 'rev:atol:lease',
                    'merchant_account_ref' => 'macc:atol:lease',
                    'capability_digest' => hash('sha256', 'atol.v5:macc:atol:lease'),
                    'terms_digest' => $termsDigest,
                    'approved_snapshot_digest' => 'sha256:'.hash('sha256', 'snap:pay-atol-lease'),
                    'amount_minor' => 122000,
                    'tax_minor' => 22000,
                    'currency' => 'RUB',
                    'placed_at' => '2026-12-14T10:00:00Z',
                    'seller_snapshot' => ['legalName' => 'OOO School', 'taxId' => '7701234567'],
                    'buyer_snapshot' => ['email' => 'parent@school.test'],
                    'tax_snapshot' => ['lines' => [['lineRef' => 'line-1', 'grossMinor' => 122000, 'taxCode' => 'RU_VAT_22']]],
                    'lines' => [['id' => 'line-1', 'component' => 'subscription.base', 'name' => 'Portal', 'quantity' => '1']],
                    'verified_dispatch' => [
                        'external_payment_ref' => 'yk_lease_1',
                        'execution_id' => $execId,
                        'provider_status' => 'succeeded',
                        'verified_amount_minor' => 122000,
                        'verified_currency' => 'RUB',
                    ],
                ], JSON_THROW_ON_ERROR),
                'created_at' => '2026-12-14 10:00:00+00',
                'updated_at' => '2026-12-14 10:00:00+00',
            ]);
            $this->writeSignedDossier($dir, $authorityKey, 'credential', [
                $merchantRev->scope, $merchantRev->revisionRef, $merchantRev->merchantAccountRef,
                $merchantRev->credentialVersionRef, $merchantRev->credentialRef->locator, 'new',
            ], ['expiresAt' => time() + 3600, 'continuityProofRef' => 'proof:new']);
            $this->writeSignedDossier($dir, $authorityKey, 'material', [
                $merchantRev->credentialRef->locator, $merchantRev->merchantAccountRef, $merchantRev->credentialVersionRef,
                'new', 'proof:new',
            ], ['expiresAt' => time() + 3600, 'credentialName' => 'ATOL_LEASE_CREDENTIAL', 'credentialDigest' => hash('sha256', $atolSecret)]);
            $expectedBinding = new \Billium\Execution\Data\FrozenBinding(
                scope: $scope,
                executionProfile: 'remote-billium',
                businessIntentRef: 'intent:pay-atol-lease',
                rootOperationRef: 'pay-atol-lease',
                merchantRevisionRef: 'rev:atol:lease',
                merchantAccountRef: 'macc:atol:lease',
                driverId: 'atol',
                driverContractVersion: 'atol.v5',
                capabilityDigest: hash('sha256', 'atol.v5:macc:atol:lease'),
                semanticDigest: $termsDigest,
                canonicalizationVersion: 'jcs.v1',
                collectionAuthorizationRef: null,
                sourceContext: 'checkout',
            );
            $this->writeSignedDossier($dir, $authorityKey, 'payment', [$expectedBinding, 'pay-atol-lease'], [
                'expiresAt' => time() + 3600,
                'legalDocumentRef' => 'legal:pay-atol-lease',
            ]);

            $now3 = 5000.0;
            $atolCalls3 = [];
            $atolHttp3 = new Factory;
            $atolHttp3->fake(function ($request) use (&$atolCalls3, &$now3) {
                $atolCalls3[] = $request->method().' '.$request->url();
                if (str_ends_with($request->url(), '/getToken')) {
                    // Simulate 14s elapsed during ATOL auth -> only 15s left (< 20s required before POST /sell).
                    $now3 += 14.0;

                    return Factory::response(['token' => 'atol-tok-lease'], 200);
                }
                self::fail('ATOL POST /sell MUST NOT execute after insufficient lease renewal: '.$request->url());
            })->preventStrayRequests();
            $this->bootMinimalFacades($atolHttp3, $db, ['edufy-billing-host.execution.directory' => $dir]);

            $rustHttp3 = new Factory;
            $rustHttp3->fake(function ($request) use ($serverPair, &$now3) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                $op = $body['command']['operation'];
                if ($op === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '120',
                        'tasks' => [[
                            'task_id' => 'tsk_atol_exp',
                            'kind' => 'fiscalize',
                            'lease_token' => 'tok_atol_1',
                            'authority_epoch' => 1,
                            'payload' => [
                                'external_id' => 'ext-atol-lease',
                                'operation_ref' => 'pay-atol-lease',
                                'receipt_kind' => 'sale',
                                'amount_minor' => 122000,
                                'currency' => 'RUB',
                                'merchant_revision_ref' => 'rev:atol:lease',
                            ],
                        ]],
                    ]);
                }
                if ($op === 'heartbeatHostTask') {
                    // Server returns a short 2.5s lease -> MUST be rejected before POST /sell!
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '121',
                        'lease_token' => 'tok_atol_2',
                        'lease_expires_at' => $now3 + 2.5,
                    ]);
                }
                self::fail('completeHostTask MUST NOT run after ATOL lease abort');
            })->preventStrayRequests();

            $config3 = new EdufyBilliumRustConfig(
                installationRef: 'edufy-test',
                environment: 'test',
                sellerEpochs: [$seller => 1],
                spiLeaseTtlSeconds: 30,
            );
            $egress3 = new EdufyDispatchEgress($this->noopWriterAdmission());
            $credentials3 = new EdufyMerchantCredentials;
            $atolDriver3 = PullHostSpiWorker::createRustFiscalDriver($egress3, $credentials3, $config3, $db);
            $merchants3 = new readonly class($merchantRev) implements MerchantRegistry
            {
                public function __construct(private MerchantRevision $rev) {}
                public function forAdmission(ExecutionScope $scope, string $revisionRef): MerchantRevision { return $this->rev; }
                public function historical(ExecutionScope $scope, string $operationRef): MerchantRevision { return $this->rev; }
                public function capabilities(string $snapshotRef): CapabilitySnapshot { throw new \LogicException('unused'); }
                public function byRevision(ExecutionScope $scope, string $revisionRef): MerchantRevision { return $this->rev; }
                public function active(ExecutionScope $scope, string $driverId): MerchantRevision { return $this->rev; }
                public function recordRevision(\Billium\Core\Contracts\Runner\TransactionContext $ctx, MerchantRevision $revision, CapabilitySnapshot $capabilities): void { throw new \LogicException('unused'); }
            };

            $worker3 = new PullHostSpiWorker(
                execution: new ExecutionTaskClient($this->makeTransport($rustHttp3, $serverPair)),
                config: $config3,
                egress: $egress3,
                fiscalDriver: $atolDriver3,
                credentials: $credentials3,
                merchants: $merchants3,
                db: $db,
                clock: static function () use (&$now3): float {
                    return $now3;
                },
            );

            $s3 = $worker3->pollOnce($seller);
            self::assertSame(0, $s3['completed']);
            self::assertSame(1, $s3['lease_lost']);
            self::assertSame('lease_expired', $s3['tasks'][0]['status']);
            self::assertSame(['POST https://testonline.atol.ru/possystem/v5/getToken'], $atolCalls3);
        } finally {
            $prevDeclared === false ? putenv('EDUFY_WIRE_CREDENTIAL_NAMES') : putenv('EDUFY_WIRE_CREDENTIAL_NAMES='.$prevDeclared);
            $prevSecret === false ? putenv('ATOL_LEASE_CREDENTIAL') : putenv('ATOL_LEASE_CREDENTIAL='.$prevSecret);
            array_map('unlink', glob($dir.'/*') ?: []);
            @rmdir($dir);
        }
    }

    /** @param array<string, mixed> $claims */
    private function writeSignedDossier(string $dir, string $authorityKey, string $kind, array $identity, array $claims): void
    {
        $digest = hash('sha256', EdufyMerchantCredentials::json($identity));
        $fullClaims = $claims + ['kind' => $kind, 'identity' => $digest];
        $sig = hash_hmac('sha256', EdufyMerchantCredentials::json($fullClaims), $authorityKey);
        file_put_contents(
            $dir.'/'.$kind.'-'.$digest.'.json',
            json_encode(['claims' => $fullClaims, 'signature' => $sig], JSON_THROW_ON_ERROR),
        );
    }

    private function issuingWriterAdmission(int &$ticketCount, int &$verifyCount): WriterAdmission
    {
        return new class($ticketCount, $verifyCount) implements WriterAdmission
        {
            public function __construct(private int &$tickets, private int &$verifies) {}

            public function ticket(DispatchRequest $request): DispatchTicket
            {
                $this->tickets++;
                $now = new DateTimeImmutable('-1 second');

                return new DispatchTicket(
                    ticketRef: 'dispatch:test:'.$this->tickets,
                    claims: $request,
                    issuerRef: 'test-issuer',
                    issuedAt: $now,
                    expiresAt: new DateTimeImmutable('+60 seconds'),
                    nonce: bin2hex(random_bytes(8)),
                    egressFenceRef: 'fence:'.$this->tickets,
                    signatureDigest: 'sig:'.$this->tickets,
                );
            }

            public function verify(DispatchTicket $ticket, DispatchRequest $request): void
            {
                $this->verifies++;
            }
        };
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
                $state = $selection->mode === 'central'
                    ? ContextState::central()
                    : ContextState::active(new IsolationContext(
                        'tenant',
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

    /** @param array<string, mixed> $extraConfig */
    private function bootMinimalFacades(Factory $httpFactory, SQLiteConnection $db, array $extraConfig = []): void
    {
        $app = new class extends Container
        {
            public function environment(string ...$environments): bool
            {
                return in_array('testing', $environments, true);
            }
        };
        $app->instance('http', $httpFactory);
        $app->instance('config', new class($extraConfig)
        {
            /** @param array<string, mixed> $extra */
            public function __construct(private array $extra) {}

            public function get(string $key, mixed $default = null): mixed
            {
                if (array_key_exists($key, $this->extra)) {
                    return $this->extra[$key];
                }

                return match ($key) {
                    'edufy-billing-host.environment' => 'test',
                    default => $default,
                };
            }
        });
        $app->instance('db', new class($db)
        {
            public function __construct(private SQLiteConnection $conn) {}

            public function getConnections(): array
            {
                return [$this->conn];
            }

            public function connection(?string $name = null): SQLiteConnection
            {
                return $this->conn;
            }
        });
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        Http::swap($httpFactory);
    }

    private function noopWriterAdmission(): WriterAdmission
    {
        return new class implements WriterAdmission
        {
            public function ticket(DispatchRequest $request): DispatchTicket
            {
                throw new \LogicException('Not used in test');
            }

            public function verify(DispatchTicket $ticket, DispatchRequest $request): void {}
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{intent: FiscalIntentRecord, merchantRevision: MerchantRevision, credentials: ResolvedCredentials, route: FiscalRoute}
     */
    private function sampleFiscalContext(string $seller, array $payload): array
    {
        $now = new DateTimeImmutable('2026-12-14T10:00:00Z');
        $scope = new ExecutionScope('edufy-test', $seller, 'test', 'checkout');
        $secretRef = new SecretRef('secret://edufy/atol/main');
        $revision = new MerchantRevision(
            revisionRef: 'mrev:atol:1',
            scope: $scope,
            merchantAccountRef: 'macc:atol:1',
            providerId: 'atol',
            driverId: 'atol',
            driverContractVersion: 'atol.v5',
            capabilitySnapshotRef: 'cap:1',
            capabilityDigest: hash('sha256', 'cap'),
            credentialRef: $secretRef,
            credentialVersionRef: 'v1',
            currencyCodes: ['RUB'],
            digest: hash('sha256', 'rev'),
            createdAt: $now,
            policy: new MerchantRevisionPolicy($now, null, null, 'atol.v5', 'wh:atol', 'cont:1', 'settle:1', 'mandate:1'),
        );
        $creds = new ResolvedCredentials('macc:atol:1', 'v1', $secretRef, 'new', $now->modify('+1 hour'), 'proof:1');
        $intent = new FiscalIntentRecord(
            id: 1,
            intentRef: 'fiscal:'.$payload['external_id'],
            scope: $scope,
            executionProfile: 'checkout',
            economicEffectRef: $payload['operation_ref'],
            rootOperationRef: $payload['operation_ref'],
            operationRef: $payload['operation_ref'],
            receiptKind: FiscalReceiptKind::Sale,
            correctionRevision: 0,
            parentFiscalIntentRef: null,
            externalId: (string) $payload['external_id'],
            fiscalRoute: FiscalRoute::FiscalDriver,
            driverId: 'atol',
            driverContractVersion: 'atol.v5',
            callbackTrustStrategy: FiscalCallbackTrustStrategy::HmacSignature,
            merchantRevisionRef: 'mrev:atol:1',
            merchantAccountRef: 'macc:atol:1',
            providerEvidenceRef: 'ev:1',
            policyVersion: 1,
            policyDigest: hash('sha256', 'policy'),
            amount: new Money((int) $payload['amount_minor'], Currency::of((string) $payload['currency'])),
            exceptional: false,
            exposureProvenance: [],
            payloadSnapshot: $payload,
            payloadDigest: hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
            state: FiscalIntentState::Prepared,
            providerReceiptId: is_string($payload['provider_receipt_id'] ?? null) ? $payload['provider_receipt_id'] : null,
            fiscalDocumentNumber: null,
            lastErrorCode: null,
            lookupAttempts: 0,
            nextLookupAt: null,
            createdAt: $now,
            updatedAt: $now,
        );

        return [
            'intent' => $intent,
            'merchantRevision' => $revision,
            'credentials' => $creds,
            'route' => FiscalRoute::FiscalDriver,
        ];
    }

    private function createSqliteDb(): SQLiteConnection
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec(<<<'SQL'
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
            CREATE TABLE trf_grant_freezes (
                id TEXT PRIMARY KEY,
                space_id TEXT,
                amount_minor TEXT NOT NULL DEFAULT '1000',
                state TEXT NOT NULL,
                reason TEXT NOT NULL,
                evidence_ref TEXT NOT NULL
            );
            CREATE TABLE bil_projection_cursors (
                seller_ref TEXT PRIMARY KEY,
                applied_seq INTEGER NOT NULL DEFAULT 0,
                halted_gap INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL
            );
            CREATE TABLE bil_document_projections (
                seller_ref TEXT NOT NULL,
                legal_document_ref TEXT NOT NULL,
                billing_account_ref TEXT NOT NULL,
                economic_ref TEXT NOT NULL,
                document_type TEXT NOT NULL,
                status TEXT NOT NULL,
                currency TEXT NOT NULL,
                total_minor INTEGER NOT NULL,
                vaulter_file_ref TEXT,
                pdf_sha256 TEXT,
                source_seq INTEGER NOT NULL,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (seller_ref, legal_document_ref)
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
            SQL);

        return new SQLiteConnection($pdo, ':memory:', '', ['driver' => 'sqlite']);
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
