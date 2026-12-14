<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Accredify\JsonCanonicalize\JCS;
use Billing\Infrastructure\Billium\Documents\DeterministicPdf;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Data\RenderDocumentInput;
use Billium\Documents\Data\RenderedArtifact;
use Billium\Execution\Contracts\Fiscal\FiscalDriver;
use Billium\Execution\Contracts\WriterAdmission;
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
use Billium\Execution\Enums\Fiscal\FiscalCallbackTrustStrategy;
use Billium\Execution\Enums\Fiscal\FiscalDriverOutcomeState;
use Billium\Execution\Enums\Fiscal\FiscalIntentState;
use Billium\Execution\Enums\Fiscal\FiscalReceiptKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use DateTimeImmutable;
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
        $refundExecId = 'exec:refund:'.$refundAcqId.':ref-01';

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
            'replay_payload' => '{}',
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
            'replay_payload' => '{}',
            'created_at' => '2026-12-14 10:02:00+00',
            'updated_at' => '2026-12-14 10:02:00+00',
        ]);
        $db->table('trf_grant_freezes')->insert([
            'id' => 'frz_01',
            'space_id' => 'edufy',
            'state' => 'frozen',
            'reason' => 'checkout_refund',
            'evidence_ref' => 'edufy:refund:ref-01',
        ]);

        // Intercept real EdufyDispatchEgress -> Http::... requests (NO paymentDispatcher closure!).
        $pspRequests = [];
        $httpFacadeFactory = new Factory;
        $httpFacadeFactory->fake(function ($request) use (&$pspRequests) {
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

        $egress = new EdufyDispatchEgress($this->noopWriterAdmission());
        $authVerified = 0;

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
            dispatchAuthorizer: static function () use (&$authVerified): void {
                $authVerified++;
            },
            db: $db,
        );

        $stats = $worker->pollOnce($seller);

        self::assertSame(2, $stats['leased']);
        self::assertSame(2, $stats['completed']);
        self::assertSame(2, $authVerified);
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

    private function bootMinimalFacades(Factory $httpFactory, SQLiteConnection $db): void
    {
        $app = new class extends Container
        {
            public function environment(string ...$environments): bool
            {
                return in_array('testing', $environments, true);
            }
        };
        $app->instance('http', $httpFactory);
        $app->instance('config', new class
        {
            public function get(string $key, mixed $default = null): mixed
            {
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
            CREATE TABLE trf_grant_freezes (
                id TEXT PRIMARY KEY,
                space_id TEXT,
                state TEXT NOT NULL,
                reason TEXT NOT NULL,
                evidence_ref TEXT NOT NULL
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
