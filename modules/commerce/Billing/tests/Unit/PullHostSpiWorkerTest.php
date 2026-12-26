<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Accredify\JsonCanonicalize\JCS;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Contracts\Payments\CheckoutRefundRequest;
use Billing\Infrastructure\Billium\Documents\DeterministicPdf;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billing\Infrastructure\Billium\Payments\YooKassaAbsenceVerifier;
use Billing\Infrastructure\Billium\Runtime\CheckoutFinancialCaller;
use Billing\Infrastructure\Billium\Runtime\EdufyCallerContext;
use Billing\Infrastructure\Billium\Runtime\FinancialSessionAuthorityClient;
use Billing\Infrastructure\BilliumRust\AcquisitionSagaReconciler;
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
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runner\StoredOutcome;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Data\Runtime\FinancialAdmissionToken;
use Billium\Core\Database\BilliumSchema;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Data\RenderDocumentInput;
use Billium\Documents\Data\RenderedArtifact;
use Billium\Execution\Contracts\Fiscal\FiscalDriver;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Contracts\WriterAdmission;
use Billium\Execution\Data\AbsenceCertificate;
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
use Billium\Execution\Data\FrozenBinding;
use Billium\Execution\Data\MaterialSnapshot;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\MerchantRevisionPolicy;
use Billium\Execution\Data\ProviderLookupResult;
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
use Billium\Execution\Enums\ProviderLookupState;
use Billium\Execution\Enums\QualificationMode;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use Billium\Execution\Internal\Merchants\DatabaseMerchantRegistry;
use Billium\Execution\Internal\Storage\DatabaseExecutionStore;
use Billium\Execution\Internal\Storage\ExecutionCodec;
use Billium\Execution\Internal\Storage\ExecutionTables;
use Billium\Laravel\DocumentsClient;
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
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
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
use Tenant\Exceptions\Context\ScopeRequired;

final class PullHostSpiWorkerTest extends TestCase
{
    private ?Container $previousContainer = null;

    private ?\Illuminate\Contracts\Foundation\Application $previousFacadeApp = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApp = Facade::getFacadeApplication();
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        if ($this->previousContainer !== null) {
            Container::setInstance($this->previousContainer);
            Facade::setFacadeApplication($this->previousFacadeApp);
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
                    'corroborated' => false,
                    'payment_journal_seq' => '45',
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
        $refundResult = $rustCompleted['tsk_refund_01'];
        self::assertSame('confirmed', $refundResult['outcome']);
        self::assertSame('refund', $refundResult['action']);
        self::assertSame('50000', $refundResult['money']['minor']);
        self::assertSame('RUB', $refundResult['money']['currency']);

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
        self::assertSame(45, (int) $refundRow->min_required_seq);

        // Recreate a lost refund response from the actual admitted attempt. Recovery must use
        // this refund's signed amount even when the payment already has earlier refunds.
        $replay = BilliumRustPaymentFacade::decodeReplayPayload($refundRow->replay_payload);
        $attempt = $replay['dispatch_claim']['attempt'];
        $binding = ExecutionCodec::decode(FrozenBinding::class, ExecutionCodec::encode($attempt['binding']));
        $metadata = $refundReq['body']['metadata'];
        self::assertSame(AuthorityClaims::bindingDigest($binding), $metadata['binding']);
        self::assertSame($refundExecId, $metadata['reference']);
        unset($replay['verified_dispatch']);
        $replay['dispatch_claim']['status'] = 'active';
        $query = $db->table('bil_acquisitions')->where('acquisition_id', $refundAcqId);
        $query->update(['state' => 'dispatched', 'external_payment_ref' => null, 'replay_payload' => json_encode($replay, JSON_THROW_ON_ERROR)]);
        $transport = $this->makeTransport($rustHttp, $serverPair);
        $credentials = new EdufyMerchantCredentials(str_repeat('r', 32));
        $reconciler = new AcquisitionSagaReconciler(new ReceivablesClient($transport), new ExecutionTaskClient($transport),
            new ReceiptRecoveryClient($transport), $config, db: $db, credentials: $credentials);
        $rub = Currency::of('RUB');
        foreach ([1 => 'dispatched', 60000 => 'succeeded'] as $refunded => $expected) {
            $material = [
                'id' => 'yk_ref_555', 'operation' => 'ref-01', 'kind' => 'refund', 'status' => 'succeeded',
                'binding' => $metadata['binding'], 'reference' => $refundExecId, 'amount' => $refundReq['body']['amount'],
                'paymentStatus' => 'succeeded', 'paymentAmount' => $chargeReq['body']['amount'],
                'refunded' => ['value' => (new Money($refunded, $rub))->amount(), 'currency' => 'RUB'],
            ];
            $evidence = $credentials->evidence($binding->scope, 'yookassa', $binding->merchantAccountRef, 'event:refund', $material, 'archive:refund');
            $snapshot = new MaterialSnapshot('ref-01', EffectKind::Refund, $binding->merchantAccountRef, 'RUB',
                new Money(150000, $rub), new Money(150000, $rub), new Money($refunded, $rub), new Money(0, $rub),
                'succeeded', null, 'yk_ref_555', $evidence->payloadDigest, [$evidence->evidenceRef], $evidence->receivedAt,
                'yk_ref_555', $metadata['binding'], $refundExecId, new Money(50000, $rub));
            $result = $reconciler->resolveAmbiguousDispatchOwnership((array) $query->first(),
                new ProviderLookupResult(ProviderLookupState::Found, $evidence, $snapshot, null, null, null));
            self::assertSame($expected, $result['outcome']);
        }
        $recovered = BilliumRustPaymentFacade::decodeReplayPayload($query->first()->replay_payload);
        self::assertSame(50000, $recovered['verified_dispatch']['verified_amount_minor']);
        self::assertSame('pay-01', $recovered['verified_dispatch']['frozen_binding']['root_operation_ref']);
    }

    public function test_completion_requires_signed_payment_fact_or_matching_render_identity_and_positive_sequence(): void
    {
        $seller = 'seller:school:11111111-1111-4111-8111-111111111111';
        $pair = sodium_crypto_sign_seed_keypair(str_repeat("\x57", 32));
        $config = new EdufyBilliumRustConfig(engine: 'rust', outgoingEnabled: true, sellerEpochs: [$seller => 1]);
        $responses = [
            'missing' => ['corroborated' => false],
            'invalid' => ['corroborated' => 'false', 'payment_journal_seq' => '45'],
            'future' => ['corroborated' => true, 'payment_journal_seq' => '46'],
            'zero' => ['corroborated' => true, 'payment_journal_seq' => '0'],
            'stale' => ['corroborated' => false, 'payment_journal_seq' => '44'],
            'earlier_fact' => ['corroborated' => true, 'payment_journal_seq' => '44'],
            'render_missing' => ['state' => 'completed'],
            'render_wrong' => ['state' => 'completed', 'task_id' => 'other'],
            'render_zero' => ['state' => 'completed', 'task_id' => 'render_zero', 'journal_seq' => '0'],
        ];
        $http = new Factory;
        $http->fake(function ($request) use ($pair, $seller, $responses) {
            $command = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR)['command'];
            if ($command['operation'] === 'leaseHostTasks') {
                $tasks = [];
                foreach (array_keys($responses) as $id) {
                    $tasks[] = ['task_id' => $id, 'kind' => str_starts_with($id, 'render_') ? 'render_document' : 'dispatch_payment',
                        'lease_token' => 'tok_'.$id, 'authority_epoch' => 1, 'payload' => ['execution_id' => 'exec_'.$id]];
                }

                return $this->signedJson($pair, ['seller_ref' => $seller, 'journal_seq' => '43', 'tasks' => $tasks]);
            }

            return $this->signedJson($pair, $responses[$command['input']['task_id']] + ['seller_ref' => $seller, 'journal_seq' => '45']);
        })->preventStrayRequests();
        $worker = new PullHostSpiWorker(new ExecutionTaskClient($this->makeTransport($http, $pair)), $config,
            paymentDispatcher: static fn () => ['provider' => 'yookassa'], documentRenderer: static fn () => []);
        $stats = $worker->pollOnce($seller);
        self::assertSame(1, $stats['completed'], json_encode($stats['tasks']));
        self::assertSame(8, $stats['failed']);
        self::assertSame('completed', array_column($stats['tasks'], 'status', 'task_id')['earlier_fact']);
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
        $renderer = new class implements DocumentRenderer
        {
            /** @var list<RenderDocumentInput> */
            public array $inputs = [];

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
            function (RequestInterface $req) use ($nodeId, $revisionId, $blobUuid) {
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
        self::assertCount(2, $renderer->inputs);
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
        $driver = new class implements FiscalDriver
        {
            public array $calls = [];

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
        self::assertSame(['register:ext_ok', 'register:ext_unknown', 'find:atol-prev-9'], $driver->calls);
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
                    'corroborated' => false,
                    'payment_journal_seq' => '102',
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
            $observedStates[] = $state->kind.':'.($state->context?->identity->id ?? 'none');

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

        // Acquisition MUST NOT be succeeded (remains claimed in `dispatched` with open discrepancy),
        // discrepancy MUST be marked, and facade MUST NOT return captured!
        $row = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('dispatched', $row->state);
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
        self::assertNull($lookup->capturedMinor);
    }

    #[TestWith(['pending', 'dispatched', 'pending'])]
    #[TestWith(['succeeded', 'succeeded', 'confirmed'])]
    #[TestWith(['canceled', 'failed', 'declined'])]
    public function test_m2_persists_before_complete_recovers_unknown_acquisition_and_resumes_without_double_charge(
        string $providerStatus,
        string $localState,
        string $outcome,
    ): void {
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
        $httpFacadeFactory->fake(function () use (&$pspCalls, $seller, $execId, $providerStatus) {
            $pspCalls++;

            return Factory::response([
                'id' => 'yk_race_1',
                'status' => $providerStatus,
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
        $completions = [];
        $rustHttp = new Factory;
        $rustHttp->fake(function ($request) use ($serverPair, &$completions, $acqId, $execId) {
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
                        'lease_token' => 'tok_race_'.count($completions),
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
                $completions[] = $body['command']['input']['result'];
                if (count($completions) === 1) {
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
                    'corroborated' => false,
                    'payment_journal_seq' => '35',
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

        // The verified provider state must survive a lost completion.
        $s1 = $worker->pollOnce($seller);
        self::assertSame(1, $s1['lease_lost']);
        self::assertSame(1, $pspCalls);
        $rowAfter1 = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame($localState, $rowAfter1->state);
        self::assertSame($execId, $rowAfter1->execution_id);
        self::assertSame('yk_race_1', $rowAfter1->external_payment_ref);
        self::assertSame('https://yookassa.ru/checkout/payments/yk_race_1', $rowAfter1->confirmation_url);

        // Attempt 2 (re-lease): resumes from durable local evidence -> completes Rust task with ZERO second PSP call!
        $s2 = $worker->pollOnce($seller);
        self::assertSame(1, $s2['completed']);
        self::assertSame(1, $pspCalls);
        self::assertCount(2, $completions);
        foreach ($completions as $result) {
            self::assertSame($outcome, $result['outcome']);
            self::assertSame('execute', $result['action']);
            self::assertSame('150000', $result['money']['minor']);
            self::assertSame('RUB', $result['money']['currency']);
        }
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
        $prevAtolSecret = getenv('ATOL_TEST_CREDENTIAL');
        $prevYkSecret = getenv('YK_TEST_CREDENTIAL');
        $prevFiscalRevision = getenv('EDUFY_FISCAL_MERCHANT_REVISION');
        $atolSecret = json_encode([
            'atolLogin' => 'atol_user',
            'atolPassword' => 'atol_pass',
            'atolGroup' => 'group_1',
            'companyEmail' => 'school@edufy.test',
            'paymentAddress' => 'https://edufy.test',
            'sno' => 'usn_income',
        ], JSON_THROW_ON_ERROR);
        $ykSecret = json_encode([
            'shopId' => 'shop_atol_e2e',
            'secretKey' => 'yk_secret_atol_e2e',
            'returnUrl' => 'https://edufy.test/return',
            'method' => 'bank_card',
        ], JSON_THROW_ON_ERROR);
        putenv('EDUFY_WIRE_CREDENTIAL_NAMES=ATOL_TEST_CREDENTIAL,YK_TEST_CREDENTIAL');
        putenv('ATOL_TEST_CREDENTIAL='.$atolSecret);
        putenv('YK_TEST_CREDENTIAL='.$ykSecret);

        try {
            $scope = new ExecutionScope('edufy-test', $seller, 'test', 'checkout');

            // M4a: Keep payment merchant (YooKassa) strictly separate from fiscal merchant (ATOL).
            $ykSecretRef = new SecretRef('secret://edufy/yookassa/main');
            $ykCap = new CapabilitySnapshot(
                snapshotRef: 'cap:yk:1',
                driverId: 'yookassa',
                driverContractVersion: 'yookassa.v1',
                capabilityVersion: '1',
                merchantAccountRef: 'macc:yk:1',
                supportedEffects: [EffectKind::Charge, EffectKind::Refund],
                currencies: ['RUB'],
                evidenceMode: ProviderEvidenceMode::CumulativeSnapshot,
                partialCapture: false,
                partialRefund: true,
                partialVoidAuthorization: false,
                authorizationExpiryEvidence: false,
                lookupByReference: false,
                inventoryComplete: false,
                absenceCertification: false,
                idempotencyValidUntil: null,
                qualificationMode: QualificationMode::ProviderVerified,
                qualificationEvidenceRef: 'qual:yk:1',
                digest: hash('sha256', 'yookassa.v1:macc:yk:1'),
                details: new CapabilityDetails(
                    '1', true, false, 'merchant_account', 86400, true, 'complete', 86400,
                    CaptureMode::None, true, true, false, false, false, true, false, false,
                    false, false, false, true, 'yookassa', 'provider_id', 'yookassa.v1',
                ),
            );
            $ykRev = new MerchantRevision(
                revisionRef: 'rev:yk:1',
                scope: $scope,
                merchantAccountRef: 'macc:yk:1',
                providerId: 'yookassa',
                driverId: 'yookassa',
                driverContractVersion: 'yookassa.v1',
                capabilitySnapshotRef: 'cap:yk:1',
                capabilityDigest: $ykCap->digest,
                credentialRef: $ykSecretRef,
                credentialVersionRef: 'v1',
                currencyCodes: ['RUB'],
                digest: hash('sha256', 'rev:yk:1'),
                createdAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                policy: new MerchantRevisionPolicy(new DateTimeImmutable('2026-12-14T10:00:00Z'), null, null, 'yookassa.v1', 'wh:yk', 'cont:yk', 'settle:yk', 'mandate:yk'),
            );

            $atolSecretRef = new SecretRef('secret://edufy/atol/main');
            $atolRev = new MerchantRevision(
                revisionRef: 'rev:atol:1',
                scope: $scope,
                merchantAccountRef: 'macc:atol:1',
                providerId: 'atol',
                driverId: 'atol',
                driverContractVersion: 'atol.v5',
                capabilitySnapshotRef: 'cap:atol:1',
                capabilityDigest: hash('sha256', 'atol.v5:macc:atol:1'),
                credentialRef: $atolSecretRef,
                credentialVersionRef: 'v1',
                currencyCodes: ['RUB'],
                digest: hash('sha256', 'rev:atol:1'),
                createdAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                policy: new MerchantRevisionPolicy(new DateTimeImmutable('2026-12-14T10:00:00Z'), null, null, 'atol.v5', 'wh:atol', 'cont:1', 'settle:1', 'mandate:1'),
            );

            $merchants = new readonly class($ykRev, $ykCap, $atolRev) implements MerchantRegistry
            {
                public function __construct(
                    private MerchantRevision $ykRev,
                    private CapabilitySnapshot $ykCap,
                    private MerchantRevision $atolRev,
                ) {}

                public function forAdmission(ExecutionScope $scope, string $revisionRef): MerchantRevision
                {
                    return match ($revisionRef) {
                        'rev:yk:1' => $this->ykRev,
                        'rev:atol:1' => $this->atolRev,
                        default => throw new DomainException('Unexpected merchant revision.'),
                    };
                }

                public function historical(ExecutionScope $scope, string $operationRef): MerchantRevision
                {
                    return $this->ykRev;
                }

                public function capabilities(string $snapshotRef): CapabilitySnapshot
                {
                    return $this->ykCap;
                }

                public function byRevision(ExecutionScope $scope, string $revisionRef): MerchantRevision
                {
                    return $this->forAdmission($scope, $revisionRef);
                }

                public function active(ExecutionScope $scope, string $driverId): MerchantRevision
                {
                    return $driverId === 'yookassa' ? $this->ykRev : $this->atolRev;
                }

                public function recordRevision(TransactionContext $ctx, MerchantRevision $revision, CapabilitySnapshot $capabilities): void
                {
                    throw new \LogicException('unused');
                }
            };

            // Sign credential & material dossiers for BOTH YooKassa (new/refund) and ATOL (new/refund/lookup).
            foreach (['new', 'refund'] as $purpose) {
                $this->writeSignedDossier($dir, $authorityKey, 'credential', [
                    $ykRev->scope, $ykRev->revisionRef, $ykRev->merchantAccountRef,
                    $ykRev->credentialVersionRef, $ykRev->credentialRef->locator, $purpose,
                ], ['expiresAt' => time() + 3600, 'continuityProofRef' => 'proof:yk:'.$purpose]);
                $this->writeSignedDossier($dir, $authorityKey, 'material', [
                    $ykRev->credentialRef->locator, $ykRev->merchantAccountRef, $ykRev->credentialVersionRef,
                    $purpose, 'proof:yk:'.$purpose,
                ], ['expiresAt' => time() + 3600, 'credentialName' => 'YK_TEST_CREDENTIAL', 'credentialDigest' => hash('sha256', $ykSecret)]);
            }
            foreach (['new', 'refund', 'lookup'] as $purpose) {
                $this->writeSignedDossier($dir, $authorityKey, 'credential', [
                    $atolRev->scope, $atolRev->revisionRef, $atolRev->merchantAccountRef,
                    $atolRev->credentialVersionRef, $atolRev->credentialRef->locator, $purpose,
                ], ['expiresAt' => time() + 3600, 'continuityProofRef' => 'proof:atol:'.$purpose]);
                $this->writeSignedDossier($dir, $authorityKey, 'material', [
                    $atolRev->credentialRef->locator, $atolRev->merchantAccountRef, $atolRev->credentialVersionRef,
                    $purpose, 'proof:atol:'.$purpose,
                ], ['expiresAt' => time() + 3600, 'credentialName' => 'ATOL_TEST_CREDENTIAL', 'credentialDigest' => hash('sha256', $atolSecret)]);
            }

            // Step 1: Generate the acquiring payment via the real BilliumRustPaymentFacade (using YooKassa revision).
            $this->bootMinimalFacades(new Factory, $db, [
                'edufy-billing-host.execution.directory' => $dir,
                'edufy-billing-host.execution.checkout_merchant_revision' => 'rev:yk:1',
                'edufy-billing-host.execution.fiscal_merchant_revision' => 'rev:atol:1',
            ]);
            $facadeServerPair = sodium_crypto_sign_seed_keypair(str_repeat("\x4b", 32));
            $capturedInvoiceInput = null;
            $facadeHttp = new Factory;
            $facadeHttp->fake(function ($request) use ($facadeServerPair, &$capturedInvoiceInput) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                $op = $body['command']['operation'] ?? '';
                if ($op === 'issueInvoiceForObligation') {
                    $capturedInvoiceInput = $body['command']['input'];
                }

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
                outgoingEnabled: true,
                sellerEpochs: [$seller => 1],
                filesActorCredential: 'actor-cred-atol',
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

            $generatedRow = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
            self::assertNotNull($generatedRow);
            $generatedReplay = BilliumRustPaymentFacade::decodeReplayPayload($generatedRow->replay_payload);
            self::assertSame('rev:yk:1', $generatedReplay['merchant_revision_ref'] ?? null);
            self::assertSame('macc:yk:1', $generatedReplay['merchant_account_ref'] ?? null);

            // Step 2: Execute ACTUAL intercepted YooKassa `dispatch_payment` via PullHostSpiWorker so the real
            // WriterAdmission FrozenBinding is persisted in `verified_dispatch['frozen_binding']` (M4a).
            $credentials = new EdufyMerchantCredentials;
            $ticketCount = 0;
            $verifyCount = 0;
            $issuingWriter = $this->issuingWriterAdmission($ticketCount, $verifyCount);
            $egress = new EdufyDispatchEgress($issuingWriter);
            $ykHttp = new Factory;
            $ykHttp->fake(function ($request) use ($generatedRow, $seller) {
                if (str_contains($request->url(), '/v3/payments')) {
                    return Factory::response([
                        'id' => 'yk_atol_e2e_1',
                        'status' => 'succeeded',
                        'test' => true,
                        'amount' => ['value' => '1220.00', 'currency' => 'RUB'],
                        'recipient' => ['account_id' => 'shop_atol_e2e'],
                        'metadata' => [
                            'operation' => 'pay-atol-1',
                            'execution_id' => $generatedRow->execution_id,
                            'seller_ref' => $seller,
                            'kind' => 'charge',
                        ],
                    ], 200);
                }
                self::fail('Unexpected YooKassa URL: '.$request->url());
            })->preventStrayRequests();
            $this->bootMinimalFacades($ykHttp, $db, [
                'edufy-billing-host.execution.directory' => $dir,
                'edufy-billing-host.execution.checkout_merchant_revision' => 'rev:yk:1',
            ]);

            $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x49", 32));
            $dispatchRustHttp = new Factory;
            $dispatchRustHttp->fake(function ($request) use ($serverPair, $acqId, $generatedRow) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '60',
                        'tasks' => [[
                            'task_id' => 'tsk_yk_pay_1',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok_yk_1',
                            'authority_epoch' => 1,
                            'payload' => [
                                'acquisition_id' => $acqId,
                                'operation_kind' => 'charge',
                                'operation_ref' => 'pay-atol-1',
                                'intent_ref' => 'intent:pay-atol-1',
                                'execution_id' => $generatedRow->execution_id,
                                'provider' => 'yookassa',
                                'amount_minor' => 122000,
                                'currency' => 'RUB',
                                'merchant_revision_ref' => 'rev:yk:1',
                            ],
                        ]],
                    ]);
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '61',
                    'corroborated' => false,
                    'payment_journal_seq' => '61',
                ]);
            })->preventStrayRequests();

            $dispatchWorker = new PullHostSpiWorker(
                execution: new ExecutionTaskClient($this->makeTransport($dispatchRustHttp, $serverPair)),
                config: $config,
                egress: $egress,
                credentials: $credentials,
                merchants: $merchants,
                writer: $issuingWriter,
                db: $db,
            );
            $dispStats = $dispatchWorker->pollOnce($seller);
            self::assertSame(1, $dispStats['completed'], json_encode($dispStats['tasks']));

            $dispatchedRow = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
            $dispatchedReplay = BilliumRustPaymentFacade::decodeReplayPayload($dispatchedRow->replay_payload);
            $persistedFrozen = $dispatchedReplay['verified_dispatch']['frozen_binding'] ?? null;
            self::assertIsArray($persistedFrozen);
            self::assertSame('yookassa', $persistedFrozen['driver_id']);
            self::assertSame('yookassa.v1', $persistedFrozen['driver_contract_version']);
            self::assertSame('rev:yk:1', $persistedFrozen['merchant_revision_ref']);

            // Sign the `payment` dossier keyed to the EXACT dispatch FrozenBinding (M4a)!
            $actualSaleBinding = new FrozenBinding(
                scope: $scope,
                executionProfile: $persistedFrozen['execution_profile'],
                businessIntentRef: $persistedFrozen['business_intent_ref'],
                rootOperationRef: $persistedFrozen['root_operation_ref'],
                merchantRevisionRef: $persistedFrozen['merchant_revision_ref'],
                merchantAccountRef: $persistedFrozen['merchant_account_ref'],
                driverId: $persistedFrozen['driver_id'],
                driverContractVersion: $persistedFrozen['driver_contract_version'],
                capabilityDigest: $persistedFrozen['capability_digest'],
                semanticDigest: $persistedFrozen['semantic_digest'],
                canonicalizationVersion: $persistedFrozen['canonicalization_version'],
                collectionAuthorizationRef: $persistedFrozen['collection_authorization_ref'],
                sourceContext: $persistedFrozen['source_context'],
            );
            $this->writeSignedDossier($dir, $authorityKey, 'payment', [$actualSaleBinding, 'pay-atol-1'], [
                'expiresAt' => time() + 3600,
                'legalDocumentRef' => 'legal:pay-atol-1',
            ]);

            // Step 3 (M4b negative probes): Missing, `draft`, and pre-completion `rendered` projections MUST
            // ALL fail closed with ZERO ATOL HTTP requests!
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
                if (str_ends_with($request->url(), '/group_1/sell_refund')) {
                    return Factory::response([
                        'uuid' => 'atol-uuid-ref-reg-1',
                        'status' => 'done',
                        'payload' => ['fiscal_document_number' => 654321],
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

            $atolDriver = PullHostSpiWorker::createRustFiscalDriver($egress, $credentials, $config, $db);
            $makeFiscalPoll = function (array $tasks, ?DocumentsClient $documents = null) use ($serverPair, $config, $egress, $atolDriver, $credentials, $merchants, $db, $seller): array {
                $completed = [];
                $rustHttp = new Factory;
                $rustHttp->fake(function ($request) use ($serverPair, $tasks, &$completed) {
                    $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                    $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                    if ($body['command']['operation'] === 'leaseHostTasks') {
                        return $this->signedJson($serverPair, [
                            'seller_ref' => $envelope['seller_ref'],
                            'journal_seq' => '80',
                            'tasks' => $tasks,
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

                $worker = new PullHostSpiWorker(
                    execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
                    config: $config,
                    egress: $egress,
                    fiscalDriver: $atolDriver,
                    credentials: $credentials,
                    merchants: $merchants,
                    db: $db,
                    documents: $documents,
                );

                return $worker->pollOnce($seller) + ['results' => $completed];
            };

            $saleTask = [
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
            ];

            // M4b Probe A: Missing document projection -> 0 ATOL calls!
            $missingStats = $makeFiscalPoll([$saleTask]);
            self::assertSame(0, $missingStats['completed']);
            self::assertSame(1, $missingStats['failed']);
            self::assertStringContainsString('Issued document does not cover the payment amount', (string) ($missingStats['tasks'][0]['error'] ?? ''));
            self::assertSame([], $atolCalls, 'Missing document projection MUST make zero ATOL calls');

            // M4b Probe B: `draft` document projection -> 0 ATOL calls!
            $db->table('bil_document_projections')->insert([
                'seller_ref' => $seller,
                'legal_document_ref' => 'legal:pay-atol-1',
                'billing_account_ref' => 'billing_account:'.$schoolId,
                'economic_ref' => 'invoice:pay-atol-1',
                'document_type' => 'invoice',
                'status' => 'draft',
                'currency' => 'RUB',
                'total_minor' => 122000,
                'source_seq' => 70,
                'updated_at' => '2026-12-14 10:00:00+00',
            ]);
            $draftStats = $makeFiscalPoll([$saleTask]);
            self::assertSame(0, $draftStats['completed']);
            self::assertSame(1, $draftStats['failed']);
            self::assertSame([], $atolCalls, 'Draft document projection MUST make zero ATOL calls');

            // M4b Probe C: `rendered` (pre-completeHostTask) document projection -> 0 ATOL calls!
            $db->table('bil_document_projections')
                ->where('seller_ref', $seller)
                ->where('legal_document_ref', 'legal:pay-atol-1')
                ->update(['status' => 'rendered']);
            $renderedStats = $makeFiscalPoll([$saleTask]);
            self::assertSame(0, $renderedStats['completed']);
            self::assertSame(1, $renderedStats['failed']);
            self::assertSame([], $atolCalls, 'Uncompleted rendered document projection MUST make zero ATOL calls');

            // Step 4: Execute REAL `render_document` completion via PullHostSpiWorker -> affirmatively marks `issued`!
            $nodeId = '44444444-4444-4444-8444-444444444444';
            $revId = '55555555-5555-4555-8555-555555555555';
            $renderMock = new MockHandler([
                function ($request) use ($nodeId, $revId) {
                    $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                    $bytes = base64_decode((string) ($body['payload']['content_base64'] ?? ''), true);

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
                                'sha256' => hash('sha256', (string) $bytes),
                                'size_bytes' => strlen((string) $bytes),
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
            $filesVault = new HttpDocumentVaultClient(
                endpoint: static fn (): OwnerEndpoint => new OwnerEndpoint('commerce', 'files', 'http://files.internal', str_repeat('a', 40), testing: true),
                catalog: new ContractCatalog(dirname(__DIR__, 5).'/contracts'),
                transport: new Client(['handler' => HandlerStack::create($renderMock)]),
            );
            $renderRustHttp = new Factory;
            $renderRustHttp->fake(function ($request) use ($serverPair, $capturedInvoiceInput, $schoolId) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if (($body['query']['operation'] ?? null) === 'listLegalDocuments') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '79',
                        'documents' => [[
                            'tenant_id' => 'edufy',
                            'installation_ref' => 'edufy-test',
                            'environment' => 'test',
                            'seller_ref' => $envelope['seller_ref'],
                            'accountRef' => 'billing_account:'.$schoolId,
                            'documentType' => 'invoice',
                            'legalDocumentRef' => 'legal:pay-atol-1',
                            'economicRef' => 'invoice:pay-atol-1',
                            'journal_seq' => '79',
                        ]],
                    ]);
                }
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '78',
                        'tasks' => [[
                            'task_id' => 'tsk_render_atol_1',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_ren_1',
                            'authority_epoch' => 1,
                            'journal_seq' => '78',
                            'payload' => [
                                'receipt' => ['invoiceRef' => 'invoice:pay-atol-1', 'invoiceNo' => 'ORD-ATOL-1'],
                                'invoice' => $capturedInvoiceInput['createInvoice'],
                                'obligation' => $capturedInvoiceInput['recordObligation'],
                            ],
                        ]],
                    ]);
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '79',
                    'task_id' => $body['command']['input']['task_id'],
                    'state' => 'completed',
                ]);
            })->preventStrayRequests();

            $renderTransport = $this->makeTransport($renderRustHttp, $serverPair);
            $renderWorker = new PullHostSpiWorker(
                execution: new ExecutionTaskClient($renderTransport),
                config: $config,
                vault: $filesVault,
                db: $db,
                documents: new DocumentsClient($renderTransport),
            );
            $renderStats = $renderWorker->pollOnce($seller);
            self::assertSame(1, $renderStats['completed'], json_encode($renderStats['tasks']));
            $issuedProj = $db->table('bil_document_projections')
                ->where('seller_ref', $seller)
                ->where('legal_document_ref', 'legal:pay-atol-1')
                ->first();
            self::assertSame('issued', $issuedProj->status);
            self::assertSame(79, (int) $issuedProj->source_seq);

            // Step 5: Initiate a REAL facade-generated refund + execute ACTUAL intercepted YooKassa refund dispatch!
            $refundRef = 'ref-atol-reg-1';
            $refundAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, $refundRef);
            $db->table('trf_grant_freezes')->insert([
                'id' => 'frz-atol-ref-1',
                'space_id' => 'space-1',
                'amount_minor' => '122000',
                'state' => 'frozen',
                'reason' => 'checkout_refund',
                'evidence_ref' => json_encode(['namespace' => 'edufy', 'type' => 'refund', 'external_id' => $refundRef], JSON_THROW_ON_ERROR),
            ]);
            $this->bootMinimalFacades($ykHttp, $db, [
                'edufy-billing-host.execution.directory' => $dir,
                'edufy-billing-host.execution.checkout_merchant_revision' => 'rev:yk:1',
                'tariffler.space_id' => 'space-1',
            ]);
            $facade->initiateRefund(new CheckoutRefundRequest(
                refundReference: $refundRef,
                paymentReference: 'pay-atol-1',
                amountMinor: 122000,
                currency: 'RUB',
                reason: 'customer_request',
                requestedAt: new DateTimeImmutable('2026-12-14T10:15:00Z'),
                freezeToken: 'frz-atol-ref-1',
            ));
            $refundRow = $db->table('bil_acquisitions')->where('acquisition_id', $refundAcqId)->first();
            self::assertNotNull($refundRow);

            $ykRefundHttp = new Factory;
            $ykRefundHttp->fake(function ($request) use ($refundRow, $refundRef, $seller) {
                if (str_contains($request->url(), '/v3/refunds')) {
                    return Factory::response([
                        'id' => 'yk_ref_e2e_1',
                        'payment_id' => 'yk_atol_e2e_1',
                        'status' => 'succeeded',
                        'test' => true,
                        'amount' => ['value' => '1220.00', 'currency' => 'RUB'],
                        'metadata' => [
                            'operation' => $refundRef,
                            'original_operation' => 'pay-atol-1',
                            'execution_id' => $refundRow->execution_id,
                            'seller_ref' => $seller,
                            'kind' => 'refund',
                        ],
                    ], 200);
                }
                self::fail('Unexpected YooKassa refund URL: '.$request->url());
            })->preventStrayRequests();
            $this->bootMinimalFacades($ykRefundHttp, $db, [
                'edufy-billing-host.execution.directory' => $dir,
                'edufy-billing-host.execution.checkout_merchant_revision' => 'rev:yk:1',
                'tariffler.space_id' => 'space-1',
            ]);

            $refundDispRustHttp = new Factory;
            $refundDispRustHttp->fake(function ($request) use ($serverPair, $refundAcqId, $refundRow, $refundRef) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '82',
                        'tasks' => [[
                            'task_id' => 'tsk_yk_ref_1',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok_yk_ref_1',
                            'authority_epoch' => 1,
                            'payload' => [
                                'acquisition_id' => $refundAcqId,
                                'operation_kind' => 'refund',
                                'refund_ref' => $refundRef,
                                'operation_ref' => $refundRef,
                                'original_payment_ref' => 'pay-atol-1',
                                'execution_id' => $refundRow->execution_id,
                                'provider' => 'yookassa',
                                'amount_minor' => 122000,
                                'currency' => 'RUB',
                                'merchant_revision_ref' => 'rev:yk:1',
                            ],
                        ]],
                    ]);
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '83',
                    'corroborated' => false,
                    'payment_journal_seq' => '83',
                ]);
            })->preventStrayRequests();

            $refundDispWorker = new PullHostSpiWorker(
                execution: new ExecutionTaskClient($this->makeTransport($refundDispRustHttp, $serverPair)),
                config: $config,
                egress: $egress,
                credentials: $credentials,
                merchants: $merchants,
                writer: $issuingWriter,
                db: $db,
            );
            $refDispStats = $refundDispWorker->pollOnce($seller);
            self::assertSame(1, $refDispStats['completed'], json_encode($refDispStats['tasks']));

            $dispatchedRefundRow = $db->table('bil_acquisitions')->where('acquisition_id', $refundAcqId)->first();
            $dispatchedRefundReplay = BilliumRustPaymentFacade::decodeReplayPayload($dispatchedRefundRow->replay_payload);
            $refundFrozen = $dispatchedRefundReplay['verified_dispatch']['frozen_binding'] ?? null;
            self::assertIsArray($refundFrozen);
            self::assertSame('pay-atol-1', $refundFrozen['root_operation_ref']);
            self::assertSame('yookassa', $refundFrozen['driver_id']);

            $actualRefundBinding = new FrozenBinding(
                scope: $scope,
                executionProfile: $refundFrozen['execution_profile'],
                businessIntentRef: $refundFrozen['business_intent_ref'],
                rootOperationRef: $refundFrozen['root_operation_ref'],
                merchantRevisionRef: $refundFrozen['merchant_revision_ref'],
                merchantAccountRef: $refundFrozen['merchant_account_ref'],
                driverId: $refundFrozen['driver_id'],
                driverContractVersion: $refundFrozen['driver_contract_version'],
                capabilityDigest: $refundFrozen['capability_digest'],
                semanticDigest: $refundFrozen['semantic_digest'],
                canonicalizationVersion: $refundFrozen['canonicalization_version'],
                collectionAuthorizationRef: $refundFrozen['collection_authorization_ref'],
                sourceContext: $refundFrozen['source_context'],
            );
            $this->writeSignedDossier($dir, $authorityKey, 'payment', [$actualRefundBinding, $refundRef], [
                'expiresAt' => time() + 3600,
                'legalDocumentRef' => 'legal:pay-atol-1',
            ]);

            // Also insert an unexecuted `invoiced` acquisition with execution_id=null -> MUST be rejected with 0 ATOL calls!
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

            // Rust host_tasks::fiscal_effect supplies PSP references and no local invoice or operation.
            putenv('EDUFY_FISCAL_MERCHANT_REVISION');
            $this->bootMinimalFacades($httpFacadeFactory, $db, [
                'edufy-billing-host.execution.directory' => $dir,
                'edufy-billing-host.execution.checkout_merchant_revision' => 'rev:yk:1',
            ]);
            $documents = new DocumentsClient($renderTransport);
            $projection = $db->table('bil_document_projections')->where('legal_document_ref', 'legal:pay-atol-1');
            $rustSale = [
                'task_id' => 'tsk_atol_sale',
                'kind' => 'fiscalize',
                'lease_token' => 'tok_a1',
                'authority_epoch' => 1,
                'causation_ref' => $acqId,
                'payload' => [
                    'provider' => 'yookassa',
                    'external_payment_ref' => 'yk_atol_e2e_1',
                    'payment_journal_seq' => '61',
                    'operation' => 'charge',
                    'receiptKind' => 'sale',
                    'money' => ['minor' => '122000', 'currency' => 'RUB'],
                ],
            ];
            $rustRefund = [
                'task_id' => 'tsk_atol_refund_register',
                'kind' => 'fiscalize',
                'lease_token' => 'tok_a_ref_reg',
                'authority_epoch' => 1,
                'causation_ref' => 'observation:refund',
                'payload' => [
                    'provider' => 'yookassa',
                    'external_payment_ref' => 'yk_ref_e2e_1',
                    'payment_journal_seq' => '83',
                    'operation' => 'refund',
                    'receiptKind' => 'refund',
                    'money' => ['minor' => '122000', 'currency' => 'RUB'],
                ],
            ];

            // Invalid or ambiguous payment facts must leave the document and ATOL untouched.
            $projection->update(['status' => 'rendered', 'source_seq' => 78]);
            $unconfigured = $makeFiscalPoll([$rustSale], $documents);
            self::assertSame(1, $unconfigured['failed']);
            self::assertStringContainsString('Merchant revision reference', $unconfigured['tasks'][0]['error']);
            putenv('EDUFY_FISCAL_MERCHANT_REVISION=rev:atol:1');
            $invalid = [
                ['external_payment_ref' => 'unknown'],
                ['provider' => 'another-provider'],
                ['receiptKind' => 'unknown'],
                ['receiptKind' => 'refund'],
                ['operation' => 'refund', 'receiptKind' => 'refund'],
                ['operation' => 'authorize'],
                ['money' => ['minor' => 122000, 'currency' => 'RUB']],
                ['money' => ['minor' => '0122000', 'currency' => 'RUB']],
                ['money' => ['minor' => '0', 'currency' => 'RUB']],
                ['money' => ['minor' => '122001', 'currency' => 'RUB']],
                ['money' => ['minor' => '122000', 'currency' => 'USD']],
            ];
            foreach ($invalid as $changes) {
                $task = $rustSale;
                $task['payload'] = $changes + $task['payload'];
                $failure = $makeFiscalPoll([$task], $documents);
                self::assertSame(1, $failure['failed'], json_encode($changes));
                self::assertSame([], $failure['results']);
            }

            $duplicate = (array) $dispatchedRow;
            $duplicate['acquisition_id'] = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'duplicate');
            $duplicate['payment_ref'] = 'duplicate';
            $db->table('bil_acquisitions')->insert($duplicate);
            $ambiguous = $rustSale;
            $ambiguous['causation_ref'] = 'observation:sale';
            $failure = $makeFiscalPoll([$ambiguous], $documents);
            self::assertSame(1, $failure['failed']);
            self::assertStringContainsString('ambiguous', $failure['tasks'][0]['error']);
            self::assertSame('rendered', (clone $projection)->value('status'));
            self::assertSame([], $atolCalls);
            self::assertSame([], $failure['results']);

            // Exact causation disambiguates the sale. The refund must use the original invoice.
            // Neither shadow payments nor other sellers can make the observation ambiguous.
            foreach ([[$seller, 1], ['seller:edufy_platform', 0]] as [$owner, $shadow]) {
                $other = (array) $dispatchedRefundRow;
                $other['acquisition_id'] = BilliumRustPaymentFacade::acquisitionIdFor($owner, 'other-refund');
                $other['payment_ref'] = 'other-refund';
                $other['seller_ref'] = $owner;
                $other['shadow_only'] = $shadow;
                $db->table('bil_acquisitions')->insert($other);
            }

            // Recover a lost render acknowledgement independently for each registration.
            $db->table('bil_acquisitions')->where('acquisition_id', $refundAcqId)->update(['invoice_ref' => null]);
            foreach ([[$rustSale, '987654'], [$rustRefund, '654321']] as [$task, $documentNumber]) {
                $projection->update(['status' => 'rendered', 'source_seq' => 78]);
                $registration = $makeFiscalPoll([$task], $documents);
                self::assertSame(1, $registration['completed'], json_encode($registration['tasks']));
                self::assertSame('issued', (clone $projection)->value('status'));
                $receipt = $registration['results'][$task['task_id']];
                self::assertSame($task['task_id'], $receipt['external_id']);
                self::assertSame($documentNumber, $receipt['fiscal_document_number']);
            }

            // Legacy refund lookup and rejection of an unexecuted acquisition.
            $stats = $makeFiscalPoll([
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
            ]);

            self::assertSame(1, $stats['completed'], json_encode($stats['tasks']));
            self::assertSame(1, $stats['failed'], 'Invoiced acquisition with null execution_id must be rejected');
            self::assertSame('failed', $stats['tasks'][1]['status']);
            self::assertStringContainsString('Missing fiscal operation', (string) ($stats['tasks'][1]['error'] ?? ''));
            self::assertSame('555777', $stats['results']['tsk_atol_refund_lookup']['fiscal_document_number']);
            self::assertContains('POST https://testonline.atol.ru/possystem/v5/group_1/sell', $atolCalls);
            self::assertContains('POST https://testonline.atol.ru/possystem/v5/group_1/sell_refund', $atolCalls);
            self::assertContains('GET https://testonline.atol.ru/possystem/v5/group_1/report/atol-uuid-ref-1', $atolCalls);
            self::assertCount(6, $atolCalls, 'Rejected invoiced acquisition must make zero ATOL HTTP calls');

            // M4b Probe D: Unreadable/missing `bil_document_projections` table MUST fail closed with 0 additional ATOL calls!
            $db->statement('DROP TABLE bil_document_projections');
            $unreadableStats = $makeFiscalPoll([$saleTask]);
            self::assertSame(0, $unreadableStats['completed']);
            self::assertSame(1, $unreadableStats['failed']);
            self::assertCount(6, $atolCalls, 'Unreadable document projections table must make zero ATOL HTTP calls');
        } finally {
            $prevDeclared === false ? putenv('EDUFY_WIRE_CREDENTIAL_NAMES') : putenv('EDUFY_WIRE_CREDENTIAL_NAMES='.$prevDeclared);
            $prevAtolSecret === false ? putenv('ATOL_TEST_CREDENTIAL') : putenv('ATOL_TEST_CREDENTIAL='.$prevAtolSecret);
            $prevYkSecret === false ? putenv('YK_TEST_CREDENTIAL') : putenv('YK_TEST_CREDENTIAL='.$prevYkSecret);
            $prevFiscalRevision === false ? putenv('EDUFY_FISCAL_MERCHANT_REVISION') : putenv('EDUFY_FISCAL_MERCHANT_REVISION='.$prevFiscalRevision);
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
                'corroborated' => false,
                'payment_journal_seq' => '92',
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
        $schema = BilliumSchema::DEFAULT_NAME;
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

        $financialCaller = new CheckoutFinancialCaller(
            $runtime,
            callerResolver: self::deferredCaller($callerContext),
        );

        // Production-faithful CallerContext that reuses CheckoutFinancialCaller::prepared($frame)
        // AND enforces the exact FinancialSessionAuthorityClient Tx0 guard on uncached acquisition!
        $callerContext = new class($runtime, $financialCaller, $db, $txLevelsObserved, $authenticatedSellers) implements CallerContext
        {
            /**
             * @param  list<int>  $txLevels
             * @param  list<string>  $sellers
             */
            public function __construct(
                private TenantRuntime $tenant,
                private CheckoutFinancialCaller $checkout,
                private SQLiteConnection $db,
                public array &$txLevels,
                public array &$sellers,
            ) {}

            public function current(): Caller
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
                    default => throw new ScopeRequired,
                };
                $this->sellers[] = $seller;

                return new Caller(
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

        $dbManager = new class($db) extends DatabaseManager
        {
            public function __construct(private SQLiteConnection $conn) {}

            public function connection($name = null): Connection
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
        $admission = new class implements FinancialSessionAdmission
        {
            public function currentToken(string $installationRef): ?FinancialAdmissionToken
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
                'corroborated' => false,
                'payment_journal_seq' => '101',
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
            if (($body['query']['operation'] ?? null) === 'listLegalDocuments') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '77',
                    'documents' => [[
                        'tenant_id' => 'edufy',
                        'installation_ref' => 'edufy-test',
                        'environment' => 'test',
                        'seller_ref' => $envelope['seller_ref'],
                        'accountRef' => 'billing_account:'.$schoolUuid,
                        'documentType' => 'invoice',
                        'legalDocumentRef' => 'legal:b2b-central-pdf',
                        'economicRef' => 'invoice:b2b-central-pdf',
                        'journal_seq' => '77',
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
            documents: new DocumentsClient($transport),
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
        self::assertSame('issued', $proj->status);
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
                    'billing_account_ref' => 'billing_account:'.$schoolId,
                    'payment_ref' => 'pay-atol-lease',
                    'invoice_ref' => 'invoice:pay-atol-lease',
                    'legal_document_ref' => 'legal:pay-atol-lease',
                    'intent_ref' => 'intent:pay-atol-lease',
                    'merchant_revision_ref' => 'rev:yk:lease',
                    'merchant_account_ref' => 'macc:yk:lease',
                    'capability_digest' => hash('sha256', 'yookassa.v1:macc:yk:lease'),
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
                        'frozen_binding' => [
                            'execution_profile' => 'remote-billium',
                            'business_intent_ref' => 'intent:pay-atol-lease',
                            'root_operation_ref' => 'pay-atol-lease',
                            'merchant_revision_ref' => 'rev:yk:lease',
                            'merchant_account_ref' => 'macc:yk:lease',
                            'driver_id' => 'yookassa',
                            'driver_contract_version' => 'yookassa.v1',
                            'capability_digest' => hash('sha256', 'yookassa.v1:macc:yk:lease'),
                            'semantic_digest' => $termsDigest,
                            'canonicalization_version' => 'jcs.v1',
                            'collection_authorization_ref' => null,
                            'source_context' => 'checkout',
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
                'created_at' => '2026-12-14 10:00:00+00',
                'updated_at' => '2026-12-14 10:00:00+00',
            ]);
            $db->table('bil_document_projections')->insert([
                'seller_ref' => $seller,
                'legal_document_ref' => 'legal:pay-atol-lease',
                'billing_account_ref' => 'billing_account:'.$schoolId,
                'economic_ref' => 'invoice:pay-atol-lease',
                'document_type' => 'invoice',
                'status' => 'issued',
                'currency' => 'RUB',
                'total_minor' => 122000,
                'source_seq' => 55,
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
            $expectedBinding = new FrozenBinding(
                scope: $scope,
                executionProfile: 'remote-billium',
                businessIntentRef: 'intent:pay-atol-lease',
                rootOperationRef: 'pay-atol-lease',
                merchantRevisionRef: 'rev:yk:lease',
                merchantAccountRef: 'macc:yk:lease',
                driverId: 'yookassa',
                driverContractVersion: 'yookassa.v1',
                capabilityDigest: hash('sha256', 'yookassa.v1:macc:yk:lease'),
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

                public function forAdmission(ExecutionScope $scope, string $revisionRef): MerchantRevision
                {
                    return $this->rev;
                }

                public function historical(ExecutionScope $scope, string $operationRef): MerchantRevision
                {
                    return $this->rev;
                }

                public function capabilities(string $snapshotRef): CapabilitySnapshot
                {
                    throw new \LogicException('unused');
                }

                public function byRevision(ExecutionScope $scope, string $revisionRef): MerchantRevision
                {
                    return $this->rev;
                }

                public function active(ExecutionScope $scope, string $driverId): MerchantRevision
                {
                    return $this->rev;
                }

                public function recordRevision(TransactionContext $ctx, MerchantRevision $revision, CapabilitySnapshot $capabilities): void
                {
                    throw new \LogicException('unused');
                }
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

    public function test_b2_facade_checkout_prepares_tx0_financial_caller_with_real_database_merchant_registry_and_skips_b2b_invoice(): void
    {
        $db = $this->createSqliteDb();
        $pdo = $db->getPdo();
        $pdo->sqliteCreateFunction('set_config', static fn (string $k, string $v, bool $local): string => $v, 3);
        $schema = 'public';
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
            SQL);

        $platformUuid = '99999999-9999-4999-8999-999999999999';
        $schoolUuid = '11111111-1111-4111-8111-111111111111';
        $sellerPlatform = 'seller:edufy_platform';
        $sellerSchool = 'seller:school:'.$schoolUuid;

        // Seed verified platform_seller & school legal entities + default billing profiles.
        $db->table('bil_legal_entities')->insert([
            [
                'id' => 'le-platform-b2',
                'owner_type' => 'platform_seller',
                'owner_id' => $platformUuid,
                'status' => 'verified',
                'legal_name' => 'OOO Edufy Platform',
                'legal_address' => 'Moscow, Central 1',
                'inn' => '7709998887',
                'kpp' => '770901001',
                'tax_regime' => 'osno',
            ],
            [
                'id' => 'le-school-b2',
                'owner_type' => 'school',
                'owner_id' => $schoolUuid,
                'status' => 'verified',
                'legal_name' => 'MBOU School B2',
                'legal_address' => 'Moscow, School 2',
                'inn' => '7701234567',
                'kpp' => '770101001',
                'tax_regime' => 'osno',
            ],
        ]);
        $db->table('bil_billing_profiles')->insert([
            [
                'id' => 'bp-platform-b2',
                'legal_entity_id' => 'le-platform-b2',
                'billium_account_ref' => 'acct:platform_seller:'.$platformUuid,
                'bank_name' => 'AO Alfa-Bank',
                'bik' => '044525225',
                'account_number' => '40702810900000000001',
                'corr_account_number' => '30101810200000000593',
                'contact_email' => 'platform@edufy.test',
                'is_default' => 1,
                'archived_at' => null,
            ],
            [
                'id' => 'bp-school-b2',
                'legal_entity_id' => 'le-school-b2',
                'billium_account_ref' => 'billing_account:'.$schoolUuid,
                'bank_name' => 'AO Sberbank',
                'bik' => '044525225',
                'account_number' => '40702810900000000002',
                'corr_account_number' => '30101810200000000593',
                'contact_email' => 'school@edufy.test',
                'is_default' => 1,
                'archived_at' => null,
            ],
        ]);

        foreach ([$sellerPlatform => 'rev:checkout:platform', $sellerSchool => 'rev:checkout:school'] as $sRef => $revRef) {
            $accRef = 'macc:'.$sRef;
            $pdo->prepare(<<<SQL
                INSERT INTO {$schema}.billium_execution_merchant_revision (
                    installation_ref, seller_ref, environment, revision_ref, merchant_account_ref,
                    provider_id, driver_id, driver_contract_version, capability_snapshot_ref,
                    capability_digest, credential_ref, credential_version_ref, currency_codes, digest,
                    created_at, valid_from, valid_until, predecessor_ref, api_profile_version,
                    webhook_route_ref, continuity_evidence_ref, settlement_account_ref, mandate_namespace_ref
                ) VALUES (
                    'edufy-test', ?, 'test', ?, ?, 'yookassa', 'yookassa', 'yookassa.v1', 'cap:1', ?,
                    'secret://edufy/yk', 'v1', '["RUB"]', ?, '2026-01-01T00:00:00Z', '2026-01-01T00:00:00Z',
                    NULL, NULL, 'yookassa.v1', 'wh:1', 'cont:1', 'settle:1', 'mandate:1'
                )
                SQL)->execute([$sRef, $revRef, $accRef, hash('sha256', 'cap:'.$accRef), hash('sha256', $revRef)]);
            $pdo->prepare(<<<SQL
                INSERT INTO {$schema}.billium_execution_merchant_lifecycle_event (
                    installation_ref, seller_ref, environment, revision_ref, purpose, action, effective_at
                ) VALUES ('edufy-test', ?, 'test', ?, 'new', 'enable_new', '2026-01-01T00:00:00Z')
                SQL)->execute([$sRef, $revRef]);
        }

        $this->bootMinimalFacades(new Factory, $db, [
            'billium.installation_ref' => 'edufy-test',
            'billium.connection' => 'commerce',
            'billium.schema' => $schema,
            'edufy-billing-host.environment' => 'test',
            'edufy-billing-host.default_seller_ref' => 'seller:edufy_platform',
            'edufy-billing-host.execution.checkout_merchant_revision' => 'rev:checkout:platform',
        ]);

        $runtime = $this->makeTenantRuntime(ContextState::missing());
        $txLevelsObserved = [];
        $authenticatedSellers = [];

        $financialCaller = new CheckoutFinancialCaller(
            $runtime,
            callerResolver: self::deferredCaller($callerContext),
        );
        $callerContext = new class($runtime, $financialCaller, $db, $txLevelsObserved, $authenticatedSellers) implements CallerContext
        {
            /**
             * @param  list<int>  $txLevels
             * @param  list<string>  $sellers
             */
            public function __construct(
                private TenantRuntime $tenant,
                private CheckoutFinancialCaller $checkout,
                private SQLiteConnection $db,
                public array &$txLevels,
                public array &$sellers,
            ) {}

            public function current(): Caller
            {
                $state = $this->tenant->current();
                $prepared = $this->checkout->prepared($state);
                if ($prepared !== null) {
                    return $prepared;
                }
                $level = $this->db->transactionLevel();
                $this->txLevels[] = $level;
                if ($level !== 0) {
                    throw new \LogicException('Financial evidence acquisition requires Tx0');
                }
                $sellerRef = $state->kind === 'central'
                    ? 'seller:edufy_platform'
                    : 'seller:'.$state->context->identity->namespace.':'.$state->context->identity->id;
                $this->sellers[] = $sellerRef;

                return new Caller(
                    $sellerRef,
                    'test',
                    'edufy-test',
                    'actor:checkout',
                    ['remote-billium', 'standalone-billium'],
                    ['checkout'],
                    ['execution.dispatch'],
                );
            }
        };

        $dbManager = new class($db) extends DatabaseManager
        {
            public function __construct(private SQLiteConnection $sqlite) {}

            public function connection($name = null): Connection
            {
                return $this->sqlite;
            }

            public function getConnections(): array
            {
                return ['commerce' => $this->sqlite];
            }
        };
        $options = new BilliumOptions(connection: 'commerce', schema: $schema);
        $runner = new class implements OperationRunner
        {
            public function run(OperationSpec $spec, Closure $operation): StoredOutcome
            {
                throw new \LogicException('unused');
            }

            public function assertCurrent(TransactionContext $context, ?string $moduleId = null): void {}
        };
        $admission = new class implements FinancialSessionAdmission
        {
            public function currentToken(string $installationRef): ?FinancialAdmissionToken
            {
                return null;
            }
        };
        $execStore = new DatabaseExecutionStore($dbManager, $runner, $callerContext, $options, $admission);
        $realRegistry = new DatabaseMerchantRegistry($execStore, $dbManager, $runner, $callerContext, $options);

        $merchantCalls = 0;
        $countingRegistry = new class($realRegistry, $merchantCalls) implements MerchantRegistry
        {
            public function __construct(private DatabaseMerchantRegistry $inner, private int &$calls) {}

            public function forAdmission(ExecutionScope $scope, string $revisionRef): MerchantRevision
            {
                $this->calls++;

                return $this->inner->forAdmission($scope, $revisionRef);
            }

            public function historical(ExecutionScope $scope, string $operationRef): MerchantRevision
            {
                return $this->inner->historical($scope, $operationRef);
            }

            public function capabilities(string $snapshotRef): CapabilitySnapshot
            {
                return $this->inner->capabilities($snapshotRef);
            }
        };

        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x53", 32));
        $rustHttp = new Factory;
        $rustHttp->fake(function ($request) use ($serverPair) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '41',
                'receipt' => [
                    'invoiceRef' => 'invoice:'.($body['command']['input']['operation_ref'] ?? 'b2'),
                    'execution_id' => $body['command']['input']['execution_id'] ?? null,
                ],
            ]);
        })->preventStrayRequests();

        $transport = $this->makeTransport($rustHttp, $serverPair);
        $facade = new BilliumRustPaymentFacade(
            receivables: new ReceivablesClient($transport),
            execution: new ExecutionTaskClient($transport),
            recovery: new ReceiptRecoveryClient($transport),
            config: new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                installationRef: 'edufy-test',
                environment: 'test',
                sellerEpochs: [$sellerPlatform => 1, $sellerSchool => 1],
            ),
            tenant: $runtime,
            db: $db,
            merchants: $countingRegistry,
            financialCaller: $financialCaller,
        );

        // 1) Central acquiring checkout through REAL DatabaseMerchantRegistry — prepares Caller at Tx0, NEVER Tx1!
        $runtime->run(
            Selection::central(new ProfileRef('laravel-scoped', 1)),
            new Purpose('billing:test'),
            fn () => $facade->initiateAcquiringPayment(new CheckoutPaymentRequest(
                paymentReference: 'pay-b2-central',
                orderRef: 'ord-b2-central',
                orderNumber: 'ORD-B2-1',
                amountMinor: 122000,
                currency: 'RUB',
                customerRef: 'school:'.$schoolUuid,
                placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                customerEmail: 'school@edufy.test',
                taxMinor: 22000,
                lines: [[
                    'id' => 'line-1',
                    'component' => 'subscription.base',
                    'name' => 'Portal',
                    'quantity' => 1,
                    'total' => 122000,
                    'tax' => 22000,
                ]],
            )),
        );
        self::assertSame([0], $txLevelsObserved, 'Central checkout merchant lookup MUST acquire authority at Tx0');
        self::assertSame([$sellerPlatform], $authenticatedSellers);
        self::assertSame(1, $merchantCalls);
        $centralRow = $db->table('bil_acquisitions')->where('payment_ref', 'pay-b2-central')->first();
        self::assertNotNull($centralRow);
        $centralReplay = BilliumRustPaymentFacade::decodeReplayPayload($centralRow->replay_payload);
        self::assertSame('macc:seller:edufy_platform', $centralReplay['merchant_account_ref'] ?? null);

        // 2) School acquiring checkout through REAL DatabaseMerchantRegistry — also Tx0!
        $this->bootMinimalFacades(new Factory, $db, [
            'billium.installation_ref' => 'edufy-test',
            'billium.connection' => 'commerce',
            'billium.schema' => $schema,
            'edufy-billing-host.environment' => 'test',
            'edufy-billing-host.default_seller_ref' => 'seller:edufy_platform',
            'edufy-billing-host.execution.checkout_merchant_revision' => 'rev:checkout:school',
        ]);
        $runtime->run(
            Selection::tenant(new IsolationIdentity('school', $schoolUuid), new ProfileRef('laravel-scoped', 1)),
            new Purpose('billing:test'),
            fn () => $facade->initiateAcquiringPayment(new CheckoutPaymentRequest(
                paymentReference: 'pay-b2-school',
                orderRef: 'ord-b2-school',
                orderNumber: 'ORD-B2-2',
                amountMinor: 122000,
                currency: 'RUB',
                customerRef: 'school:'.$schoolUuid,
                placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                customerEmail: 'school@edufy.test',
                taxMinor: 22000,
                lines: [[
                    'id' => 'line-1',
                    'component' => 'subscription.base',
                    'name' => 'Portal',
                    'quantity' => 1,
                    'total' => 122000,
                    'tax' => 22000,
                ]],
            )),
        );
        self::assertSame([0, 0], $txLevelsObserved);
        self::assertSame([$sellerPlatform, $sellerSchool], $authenticatedSellers);
        self::assertSame(2, $merchantCalls);

        // 3) Central B2B invoice (invoice-only) MUST NOT call payment MerchantRegistry::forAdmission() at all!
        $this->bootMinimalFacades(new Factory, $db, [
            'billium.installation_ref' => 'edufy-test',
            'billium.connection' => 'commerce',
            'billium.schema' => $schema,
            'edufy-billing-host.environment' => 'test',
            'edufy-billing-host.default_seller_ref' => 'seller:edufy_platform',
            'edufy-billing-host.execution.checkout_merchant_revision' => 'rev:checkout:platform',
        ]);
        $runtime->run(
            Selection::central(new ProfileRef('laravel-scoped', 1)),
            new Purpose('billing:test'),
            fn () => $facade->issueB2bInvoice(new CheckoutPaymentRequest(
                paymentReference: 'b2b-b2-central',
                orderRef: 'ord-b2b-b2',
                orderNumber: 'ORD-B2B-B2',
                amountMinor: 122000,
                currency: 'RUB',
                customerRef: 'school:'.$schoolUuid,
                placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                customerEmail: 'school@edufy.test',
                taxMinor: 22000,
                lines: [[
                    'id' => 'line-1',
                    'component' => 'subscription.base',
                    'name' => 'Portal',
                    'quantity' => 1,
                    'total' => 122000,
                    'tax' => 22000,
                ]],
            )),
        );
        self::assertSame(2, $merchantCalls, 'Invoice-only B2B operation must not acquire payment merchant evidence');
        self::assertSame([0, 0], $txLevelsObserved);
    }

    public function test_b3_already_queued_payment_is_blocked_after_ambiguous_compensation_and_cas_race_preserves_recorded_evidence(): void
    {
        $db = $this->createSqliteDb();
        $schoolId = '11111111-1111-4111-8111-111111111111';
        $seller = 'seller:school:'.$schoolId;
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-b3-queued');
        $execId = BilliumRustPaymentFacade::executionIdFor($acqId, 'pay-b3-queued');

        $replay = [
            'acquisition_id' => $acqId,
            'acquisition_kind' => 'acquiring',
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'billing_account_ref' => 'billing_account:'.$schoolId,
            'order_ref' => 'ord-b3-queued',
            'payment_ref' => 'pay-b3-queued',
            'obligation_ref' => 'debt:pay-b3-queued',
            'invoice_ref' => 'invoice:pay-b3-queued',
            'intent_ref' => 'intent:pay-b3-queued',
            'execution_id' => $execId,
            'provider' => 'yookassa',
            'amount_minor' => 122000,
            'currency' => 'RUB',
            'shadow_only' => false,
        ];
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $acqId,
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-b3-queued',
            'payment_ref' => 'pay-b3-queued',
            'state' => 'unknown',
            'version' => 3,
            'min_required_seq' => 30,
            'invoice_ref' => 'invoice:pay-b3-queued',
            'execution_id' => null,
            'replay_payload' => json_encode($replay, JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        // Step 1: Receipt recovery returns invoice, intent, AND admission receipts; explicit compensation
        // sends `issueCreditNote` whose response is LOST (timeout) -> reconciler persists `unknown` + `compensation_intent`.
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x54", 32));
        $creditNoteSent = false;
        $recHttp = new Factory;
        $recHttp->fake(function ($request) use ($serverPair, $acqId, $execId, &$creditNoteSent) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                $key = (string) ($body['commandKey'] ?? '');
                if ($key === BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_INVOICE)) {
                    return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '31', 'receipt' => ['invoiceRef' => 'invoice:pay-b3-queued']]);
                }
                if ($key === BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_INTENT)) {
                    return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '32', 'receipt' => ['status' => 'ok']]);
                }
                if ($key === BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_ADMIT)) {
                    return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '33', 'receipt' => ['execution_id' => $execId]]);
                }

                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '33', 'receipt' => null]);
            }
            if (($body['query'] ?? null) === 'listByCausation') {
                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '33', 'receipts' => []]);
            }
            if (($body['command']['operation'] ?? null) === 'issueCreditNote') {
                $creditNoteSent = true;
                throw new ConnectionException('Lost credit-note acknowledgement');
            }
            self::fail('Unexpected reconciler op: '.json_encode($body));
        })->preventStrayRequests();

        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            installationRef: 'edufy-test',
            environment: 'test',
            outgoingEnabled: true,
            sellerEpochs: [$seller => 1],
        );
        $recTransport = $this->makeTransport($recHttp, $serverPair);
        $reconciler = new AcquisitionSagaReconciler(
            receivables: new ReceivablesClient($recTransport),
            execution: new ExecutionTaskClient($recTransport),
            recovery: new ReceiptRecoveryClient($recTransport),
            config: $config,
            db: $db,
        );

        $rowBefore = (array) $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        $recOut = $reconciler->reconcileOne($rowBefore, compensate: true);
        self::assertTrue($creditNoteSent);
        self::assertSame('unknown', $recOut['outcome']);
        $afterRec = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        $afterRecReplay = BilliumRustPaymentFacade::decodeReplayPayload($afterRec->replay_payload);
        self::assertIsArray($afterRecReplay['compensation_intent'] ?? null);

        // Step 2: Previously queued `dispatch_payment` task is leased -> MUST execute ZERO YooKassa calls
        // and NEVER advance acquisition to `dispatched`!
        $ykRequests = 0;
        $ykHttp = new Factory;
        $ykHttp->fake(function () use (&$ykRequests) {
            $ykRequests++;

            return Factory::response(['id' => 'yk_should_never_run', 'status' => 'pending'], 200);
        })->preventStrayRequests();
        $this->bootMinimalFacades($ykHttp, $db);

        $workerRustHttp = new Factory;
        $workerRustHttp->fake(function ($request) use ($serverPair, $acqId, $execId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if ($body['command']['operation'] === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '34',
                    'tasks' => [[
                        'task_id' => 'tsk_queued_after_comp',
                        'kind' => 'dispatch_payment',
                        'lease_token' => 'tok_comp_1',
                        'authority_epoch' => 1,
                        'payload' => [
                            'acquisition_id' => $acqId,
                            'operation_kind' => 'charge',
                            'operation_ref' => 'pay-b3-queued',
                            'execution_id' => $execId,
                            'provider' => 'yookassa',
                            'amount_minor' => 122000,
                            'currency' => 'RUB',
                        ],
                    ]],
                ]);
            }
            self::fail('completeHostTask MUST NOT run for compensation-prohibited dispatch');
        })->preventStrayRequests();

        $b3Tickets = 0;
        $b3Verifies = 0;
        $b3Writer = $this->issuingWriterAdmission($b3Tickets, $b3Verifies);
        $worker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($workerRustHttp, $serverPair)),
            config: $config,
            egress: new EdufyDispatchEgress($b3Writer),
            writer: $b3Writer,
            merchantAuthResolver: static fn (): array => ['shopId' => 'shop_1', 'secretKey' => 'sec_1', 'returnUrl' => 'https://edufy.test/r', 'method' => 'bank_card'],
            db: $db,
        );
        $stats = $worker->pollOnce($seller);
        self::assertSame(0, $stats['completed']);
        self::assertSame(1, $stats['failed']);
        self::assertStringContainsString('Compensation intent', (string) ($stats['tasks'][0]['error'] ?? ''));
        self::assertSame(0, $ykRequests, 'Queued payment task MUST make ZERO YooKassa calls after compensation_intent');
        self::assertSame(0, $b3Tickets, 'Blocked payment task MUST NOT acquire a DispatchTicket');
        $afterLease = $db->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
        self::assertSame('unknown', $afterLease->state, 'Acquisition MUST NOT transition to dispatched');

        // Step 3: Concurrent CAS race — worker verifies admitted row (no compensation yet), then a competing
        // compensation commits BEFORE `claimAcquisitionForDispatch()` -> CAS fails closed with 0 YooKassa calls!
        $raceAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-b3-race');
        $raceExecId = BilliumRustPaymentFacade::executionIdFor($raceAcqId, 'pay-b3-race');
        $raceReplay = $replay;
        $raceReplay['acquisition_id'] = $raceAcqId;
        $raceReplay['payment_ref'] = 'pay-b3-race';
        $raceReplay['execution_id'] = $raceExecId;
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $raceAcqId,
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-b3-race',
            'payment_ref' => 'pay-b3-race',
            'state' => 'admitted',
            'version' => 4,
            'min_required_seq' => 40,
            'invoice_ref' => 'invoice:pay-b3-race',
            'execution_id' => $raceExecId,
            'replay_payload' => json_encode($raceReplay, JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        $raceRustHttp = new Factory;
        $raceRustHttp->fake(function ($request) use ($serverPair, $raceAcqId, $raceExecId) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if ($body['command']['operation'] === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '41',
                    'tasks' => [[
                        'task_id' => 'tsk_b3_race',
                        'kind' => 'dispatch_payment',
                        'lease_token' => 'tok_race_1',
                        'authority_epoch' => 1,
                        'payload' => [
                            'acquisition_id' => $raceAcqId,
                            'operation_kind' => 'charge',
                            'operation_ref' => 'pay-b3-race',
                            'execution_id' => $raceExecId,
                            'provider' => 'yookassa',
                            'amount_minor' => 122000,
                            'currency' => 'RUB',
                        ],
                    ]],
                ]);
            }
            self::fail('completeHostTask MUST NOT run after lost dispatch CAS claim');
        })->preventStrayRequests();

        $raceWorker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($raceRustHttp, $serverPair)),
            config: $config,
            egress: new EdufyDispatchEgress($b3Writer),
            writer: $b3Writer,
            dispatchAuthorizer: static function () use ($db, $raceAcqId, $raceReplay): void {
                // Simulate competing compensation committing RIGHT BEFORE claimAcquisitionForDispatch()!
                $compReplay = $raceReplay;
                $compReplay['compensation_intent'] = ['started_at' => '2026-12-14T10:05:00Z', 'reason' => 'race'];
                $db->table('bil_acquisitions')->where('acquisition_id', $raceAcqId)->update([
                    'state' => 'unknown',
                    'version' => 5,
                    'replay_payload' => json_encode($compReplay, JSON_THROW_ON_ERROR),
                ]);
            },
            merchantAuthResolver: static fn (): array => ['shopId' => 'shop_1', 'secretKey' => 'sec_1', 'returnUrl' => 'https://edufy.test/r', 'method' => 'bank_card'],
            db: $db,
        );
        $raceStats = $raceWorker->pollOnce($seller);
        self::assertSame(0, $raceStats['completed']);
        self::assertSame(1, $raceStats['failed']);
        self::assertStringContainsString('lost CAS', (string) ($raceStats['tasks'][0]['error'] ?? ''));
        self::assertSame(0, $ykRequests, 'Lost dispatch CAS claim MUST make ZERO YooKassa calls');

        // Step 4: Already-recorded provider evidence (`verified_dispatch` + `external_payment_ref`) on a
        // compensation-marked row is preserved for reconciliation without initiating another PSP request!
        $presAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-b3-preserved');
        $presExecId = BilliumRustPaymentFacade::executionIdFor($presAcqId, 'pay-b3-preserved');
        $presReplay = $replay;
        $presReplay['acquisition_id'] = $presAcqId;
        $presReplay['payment_ref'] = 'pay-b3-preserved';
        $presReplay['execution_id'] = $presExecId;
        $presReplay['compensation_intent'] = ['started_at' => '2026-12-14T10:06:00Z', 'reason' => 'late_comp'];
        $presReplay['verified_dispatch'] = [
            'external_payment_ref' => 'yk_already_recorded_1',
            'execution_id' => $presExecId,
            'provider_status' => 'pending',
            'verified_amount_minor' => 122000,
            'verified_currency' => 'RUB',
            'provider_evidence_digest' => hash('sha256', 'yk_already_recorded_1'),
        ];
        $db->table('bil_acquisitions')->insert([
            'acquisition_id' => $presAcqId,
            'seller_ref' => $seller,
            'authority_epoch' => 1,
            'acquisition_kind' => 'acquiring',
            'shadow_only' => 0,
            'order_ref' => 'ord-b3-pres',
            'payment_ref' => 'pay-b3-preserved',
            'state' => 'unknown',
            'version' => 6,
            'min_required_seq' => 45,
            'invoice_ref' => 'invoice:pay-b3-preserved',
            'execution_id' => $presExecId,
            'external_payment_ref' => 'yk_already_recorded_1',
            'replay_payload' => json_encode($presReplay, JSON_THROW_ON_ERROR),
            'created_at' => '2026-12-14 10:00:00+00',
            'updated_at' => '2026-12-14 10:00:00+00',
        ]);

        $completedPreserved = null;
        $presRustHttp = new Factory;
        $presRustHttp->fake(function ($request) use ($serverPair, $presAcqId, $presExecId, &$completedPreserved) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if ($body['command']['operation'] === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '46',
                    'tasks' => [[
                        'task_id' => 'tsk_b3_pres',
                        'kind' => 'dispatch_payment',
                        'lease_token' => 'tok_pres_1',
                        'authority_epoch' => 1,
                        'payload' => [
                            'acquisition_id' => $presAcqId,
                            'operation_kind' => 'charge',
                            'operation_ref' => 'pay-b3-preserved',
                            'execution_id' => $presExecId,
                            'provider' => 'yookassa',
                            'amount_minor' => 122000,
                            'currency' => 'RUB',
                        ],
                    ]],
                ]);
            }
            $completedPreserved = $body['command']['input']['result'];

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '47',
                'corroborated' => false,
                'payment_journal_seq' => '47',
            ]);
        })->preventStrayRequests();

        $presWorker = new PullHostSpiWorker(
            execution: new ExecutionTaskClient($this->makeTransport($presRustHttp, $serverPair)),
            config: $config,
            egress: new EdufyDispatchEgress($this->noopWriterAdmission()),
            writer: $this->noopWriterAdmission(),
            db: $db,
        );
        $presStats = $presWorker->pollOnce($seller);
        self::assertSame(1, $presStats['completed']);
        self::assertSame('yk_already_recorded_1', $completedPreserved['external_payment_ref'] ?? null);
        self::assertSame(0, $ykRequests, 'Resuming already-recorded provider evidence MUST make ZERO YooKassa calls');
        $afterPres = $db->table('bil_acquisitions')->where('acquisition_id', $presAcqId)->first();
        self::assertSame('unknown', $afterPres->state, 'Preserved evidence must not overwrite compensation-marked state');
    }

    public function test_b3_r6_two_connection_post_claim_compensation_is_mutually_exclusive_and_requires_explicit_resolution(): void
    {
        $dbFile = tempnam(sys_get_temp_dir(), 'edufy_p31_b3_');
        self::assertIsString($dbFile);

        $dir = $dbFile.'.proofs';
        mkdir($dir, 0700);
        $credentials = new EdufyMerchantCredentials(str_repeat('e', 32));
        $authorityKey = str_repeat('k', 32);
        $absenceKey = str_repeat('a', 32);
        file_put_contents($dir.'/billing.authority.key', $authorityKey);
        file_put_contents($dir.'/billing.absence.key', $absenceKey);
        try {
            $workerDb = $this->createSqliteDb($dbFile);
            $reconcilerDb = $this->openSqliteConnection($dbFile);

            $schoolId = '11111111-1111-4111-8111-111111111111';
            $seller = 'seller:school:'.$schoolId;
            $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-b3-r6-claimed');
            $execId = BilliumRustPaymentFacade::executionIdFor($acqId, 'pay-b3-r6-claimed');
            $replay = [
                'acquisition_id' => $acqId,
                'acquisition_kind' => 'acquiring',
                'seller_ref' => $seller,
                'authority_epoch' => 1,
                'billing_account_ref' => 'billing_account:'.$schoolId,
                'order_ref' => 'ord-b3-r6',
                'payment_ref' => 'pay-b3-r6-claimed',
                'obligation_ref' => 'debt:pay-b3-r6-claimed',
                'invoice_ref' => 'invoice:pay-b3-r6-claimed',
                'intent_ref' => 'intent:pay-b3-r6-claimed',
                'execution_id' => $execId,
                'provider' => 'yookassa',
                'amount_minor' => 122000,
                'currency' => 'RUB',
                'shadow_only' => false,
            ];
            $workerDb->table('bil_acquisitions')->insert([
                'acquisition_id' => $acqId,
                'seller_ref' => $seller,
                'authority_epoch' => 1,
                'acquisition_kind' => 'acquiring',
                'shadow_only' => 0,
                'order_ref' => 'ord-b3-r6',
                'payment_ref' => 'pay-b3-r6-claimed',
                'state' => 'unknown',
                'version' => 3,
                'min_required_seq' => 30,
                'invoice_ref' => 'invoice:pay-b3-r6-claimed',
                'execution_id' => null,
                'replay_payload' => json_encode($replay, JSON_THROW_ON_ERROR),
                'created_at' => '2026-12-14 10:00:00+00',
                'updated_at' => '2026-12-14 10:00:00+00',
            ]);
            $staleRowV3 = (array) $reconcilerDb->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();

            $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x58", 32));
            $creditNotesSent = 0;
            $recHttp = new Factory;
            $recHttp->fake(function ($request) use ($serverPair, $acqId, $execId, &$creditNotesSent) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if (($body['query'] ?? null) === 'findCommandReceipt') {
                    $key = (string) ($body['commandKey'] ?? '');
                    if ($key === BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_INVOICE)) {
                        return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '31', 'receipt' => ['invoiceRef' => 'invoice:pay-b3-r6-claimed']]);
                    }
                    if ($key === BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_INTENT)) {
                        return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '32', 'receipt' => ['status' => 'ok']]);
                    }
                    if ($key === BilliumRustPaymentFacade::commandKey($acqId, BilliumRustPaymentFacade::STEP_ADMIT)) {
                        return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '33', 'receipt' => ['execution_id' => $execId]]);
                    }

                    return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '33', 'receipt' => null]);
                }
                if (($body['query'] ?? null) === 'listByCausation') {
                    return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '33', 'receipts' => []]);
                }
                if (($body['command']['operation'] ?? null) === 'issueCreditNote') {
                    $creditNotesSent++;

                    return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '99', 'receipt' => ['creditNoteRef' => 'cn:r6']]);
                }
                self::fail('Unexpected reconciler op: '.json_encode($body));
            })->preventStrayRequests();

            $config = new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                installationRef: 'edufy-test',
                environment: 'test',
                outgoingEnabled: true,
                sellerEpochs: [$seller => 1],
            );
            $recTransport = $this->makeTransport($recHttp, $serverPair);
            $reconciler = new AcquisitionSagaReconciler(
                receivables: new ReceivablesClient($recTransport),
                execution: new ExecutionTaskClient($recTransport),
                recovery: new ReceiptRecoveryClient($recTransport),
                config: $config,
                credentials: $credentials,
                absenceVerifier: new YooKassaAbsenceVerifier($credentials),
                db: $reconcilerDb,
            );

            $ykRequests = 0;
            $ykHttp = new Factory;
            $ykHttp->fake(function ($request) use (&$ykRequests, $execId, $seller) {
                $ykRequests++;

                return Factory::response([
                    'id' => 'yk_claimed_r6_1',
                    'status' => 'succeeded',
                    'test' => true,
                    'recipient' => ['account_id' => 'shop_1'],
                    'amount' => ['value' => '1220.00', 'currency' => 'RUB'],
                    'metadata' => [
                        'operation' => 'pay-b3-r6-claimed',
                        'execution_id' => $execId,
                        'seller_ref' => $seller,
                        'kind' => 'charge',
                    ],
                ], 200);
            })->preventStrayRequests();
            $this->bootMinimalFacades($ykHttp, $workerDb, [
                'edufy-billing-host.execution.directory' => $dir,
                'edufy-billing-host.execution.absence_issuer' => 'edufy-absence-verifier',
            ]);

            $workerRustHttp = new Factory;
            $workerRustHttp->fake(function ($request) use ($serverPair, $acqId, $execId) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '34',
                        'tasks' => [[
                            'task_id' => 'tsk_b3_r6_1',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok_r6_1',
                            'authority_epoch' => 1,
                            'payload' => [
                                'acquisition_id' => $acqId,
                                'operation_kind' => 'charge',
                                'operation_ref' => 'pay-b3-r6-claimed',
                                'execution_id' => $execId,
                                'provider' => 'yookassa',
                                'amount_minor' => 122000,
                                'currency' => 'RUB',
                            ],
                        ]],
                    ]);
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '35',
                    'corroborated' => false,
                    'payment_journal_seq' => '35',
                ]);
            })->preventStrayRequests();

            // Intercept inside WriterAdmission::ticket() — strictly AFTER claimAcquisitionForDispatch()
            // commits & reloads `dispatched` v4, and BEFORE YooKassa egress!
            $freshOutcome = null;
            $staleOutcome = null;
            $baseTickets = 0;
            $baseVerifies = 0;
            $innerWriter = $this->issuingWriterAdmission($baseTickets, $baseVerifies);
            $r6Writer = new class($innerWriter, $reconcilerDb, $reconciler, $acqId, $staleRowV3, $freshOutcome, $staleOutcome) implements WriterAdmission
            {
                public function __construct(
                    private WriterAdmission $inner,
                    private SQLiteConnection $reconcilerDb,
                    private AcquisitionSagaReconciler $reconciler,
                    private string $acqId,
                    /** @var array<string, mixed> */
                    private array $staleRowV3,
                    /** @var ?array<string, mixed> */
                    public ?array &$freshOutcome,
                    /** @var ?array<string, mixed> */
                    public ?array &$staleOutcome,
                ) {}

                public function ticket(DispatchRequest $request): DispatchTicket
                {
                    // Connection 2 observes freshly claimed acquisition (`dispatched`, version 4) and tries to compensate!
                    $claimedOnConn2 = (array) $this->reconcilerDb->table('bil_acquisitions')
                        ->where('acquisition_id', $this->acqId)
                        ->first();
                    TestCase::assertSame('dispatched', $claimedOnConn2['state']);
                    TestCase::assertSame(4, (int) $claimedOnConn2['version']);
                    $claimedReplay = BilliumRustPaymentFacade::decodeReplayPayload($claimedOnConn2['replay_payload']);
                    TestCase::assertSame('active', $claimedReplay['dispatch_claim']['status'] ?? null);

                    $foreign = new AbsenceCertificate(
                        'unverified', new FrozenBinding($request->scope, 'remote-billium', 'intent:'.$request->operationRef,
                            $request->operationRef, 'rev:yk:1', 'macc:yk:1', 'yookassa', 'yookassa.v1',
                            $request->capabilityDigest, 'digest', 'jcs.v1', null, 'checkout'),
                        'other-execution', 'yookassa', 'wm:1', new DateTimeImmutable('-2 hours'), new DateTimeImmutable('-1 hour'),
                        'manifest', 'retirement', 'fence', 'qual', 'issuer', 'unsigned', new DateTimeImmutable('-1 minute'),
                    );
                    $release = $this->reconciler->resolveAmbiguousDispatchOwnership($claimedOnConn2,
                        new ProviderLookupResult(ProviderLookupState::CertifiedAbsent, null, null, $foreign, null, null), true);
                    TestCase::assertFalse($release['dispatch_claim_released']);
                    TestCase::assertSame('dispatched', $release['outcome']);
                    $this->freshOutcome = $this->reconciler->reconcileOne($claimedOnConn2, compensate: true);
                    // Also attempt compensation with stale pre-claim snapshot (v3, `unknown`) -> CAS MUST reject!
                    $this->staleOutcome = $this->reconciler->reconcileOne($this->staleRowV3, compensate: true);

                    return $this->inner->ticket($request);
                }

                public function verify(DispatchTicket $ticket, DispatchRequest $request): void
                {
                    $this->inner->verify($ticket, $request);
                }
            };

            $worker = new PullHostSpiWorker(
                execution: new ExecutionTaskClient($this->makeTransport($workerRustHttp, $serverPair)),
                config: $config,
                egress: new EdufyDispatchEgress($r6Writer),
                writer: $r6Writer,
                merchantAuthResolver: static fn (): array => ['shopId' => 'shop_1', 'secretKey' => 'sec_1', 'returnUrl' => 'https://edufy.test/r', 'method' => 'bank_card'],
                db: $workerDb,
            );
            $stats = $worker->pollOnce($seller);
            self::assertSame(1, $stats['completed'], json_encode($stats['tasks']));
            self::assertSame(1, $ykRequests);
            self::assertSame(0, $creditNotesSent, 'Competing compensation MUST NOT issue credit note while dispatch claim owns acquisition');
            self::assertSame('dispatched', $freshOutcome['outcome'] ?? null);
            self::assertTrue((bool) ($freshOutcome['compensation_deferred'] ?? false));
            self::assertSame('unresolved_dispatch_claim', $freshOutcome['deferral_reason'] ?? null);
            self::assertSame('dispatched', $staleOutcome['outcome'] ?? null);
            self::assertTrue((bool) ($staleOutcome['compensation_deferred'] ?? false));

            $finalRow = $reconcilerDb->table('bil_acquisitions')->where('acquisition_id', $acqId)->first();
            $finalReplay = BilliumRustPaymentFacade::decodeReplayPayload($finalRow->replay_payload);
            self::assertSame('succeeded', $finalRow->state);
            self::assertSame(6, (int) $finalRow->version);
            $attempt = $finalReplay['dispatch_claim']['attempt'];
            self::assertSame('tsk_b3_r6_1', $attempt['attempt_ref']);
            self::assertSame('fence:1', $attempt['egress_fence_ref']);
            self::assertSame('pay-b3-r6-claimed', $attempt['binding']['rootOperationRef']);
            self::assertSame('yk_claimed_r6_1', $finalRow->external_payment_ref);
            self::assertArrayNotHasKey('compensation_intent', $finalReplay);

            // Subtest B: Ambiguous provider execution after dispatch claim requires explicit VerifiedAbsent resolution
            // before compensation can acquire ownership; once released, queued dispatch MUST make ZERO YooKassa calls!
            $ambigAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-b3-r6-ambig');
            $ambigExecId = BilliumRustPaymentFacade::executionIdFor($ambigAcqId, 'pay-b3-r6-ambig');
            $ambigReplay = $replay;
            $ambigReplay['acquisition_id'] = $ambigAcqId;
            $ambigReplay['payment_ref'] = 'pay-b3-r6-ambig';
            $ambigReplay['invoice_ref'] = 'invoice:pay-b3-r6-ambig';
            $ambigReplay['execution_id'] = $ambigExecId;
            $r6Scope = new ExecutionScope('edufy-test', $seller, 'test', 'checkout');
            $ambigBinding = new FrozenBinding(
                scope: $r6Scope,
                executionProfile: 'remote-billium',
                businessIntentRef: 'intent:pay-b3-r6-ambig',
                rootOperationRef: 'pay-b3-r6-ambig',
                merchantRevisionRef: 'rev:yk:1',
                merchantAccountRef: 'macc:yk:1',
                driverId: 'yookassa',
                driverContractVersion: 'yookassa.v1',
                capabilityDigest: hash('sha256', 'cap:yk:1'),
                semanticDigest: hash('sha256', 'sem:pay-b3-r6-ambig'),
                canonicalizationVersion: 'edufy.v1',
                collectionAuthorizationRef: null,
                sourceContext: 'checkout',
            );
            $attempt['binding'] = ExecutionCodec::value($ambigBinding);
            $attempt['attempt_ref'] = 'tsk_crashed';
            $attempt['operation_ref'] = 'pay-b3-r6-ambig';
            $attempt['request_deadline'] = (new DateTimeImmutable('-10 minutes'))->format(DATE_ATOM);
            $attempt['capabilities'] = array_replace($attempt['capabilities'], [
                'absenceCertification' => true, 'inventoryComplete' => true, 'lookupByReference' => true,
                'merchantAccountRef' => $ambigBinding->merchantAccountRef, 'digest' => $ambigBinding->capabilityDigest,
                'qualificationEvidenceRef' => 'qual:1',
            ]);
            $ambigReplay['dispatch_claim'] = [
                'execution_id' => $ambigExecId,
                'task_id' => 'tsk_crashed',
                'claimed_at' => (new DateTimeImmutable('-15 minutes'))->format(DATE_ATOM),
                'attempt' => $attempt,
                'status' => 'active',
            ];
            $workerDb->table('bil_acquisitions')->insert([
                'acquisition_id' => $ambigAcqId,
                'seller_ref' => $seller,
                'authority_epoch' => 1,
                'acquisition_kind' => 'acquiring',
                'shadow_only' => 0,
                'order_ref' => 'ord-b3-r6-ambig',
                'payment_ref' => 'pay-b3-r6-ambig',
                'state' => 'dispatched',
                'version' => 4,
                'min_required_seq' => 40,
                'invoice_ref' => 'invoice:pay-b3-r6-ambig',
                'execution_id' => $ambigExecId,
                'replay_payload' => json_encode($ambigReplay, JSON_THROW_ON_ERROR),
                'created_at' => '2026-12-14 10:00:00+00',
                'updated_at' => '2026-12-14 10:01:00+00',
            ]);

            $ambigRow = (array) $reconcilerDb->table('bil_acquisitions')->where('acquisition_id', $ambigAcqId)->first();
            $unavailOut = $reconciler->resolveAmbiguousDispatchOwnership(
                $ambigRow,
                new ProviderLookupResult(ProviderLookupState::Unavailable, null, null, null, 'provider_timeout', null),
                compensateAfterRelease: true,
            );
            self::assertFalse((bool) ($unavailOut['dispatch_claim_released'] ?? true));
            self::assertSame('ambiguous_provider_execution', $unavailOut['deferral_reason'] ?? null);
            self::assertSame(0, $creditNotesSent);

            $from = new DateTimeImmutable('-20 minutes');
            $through = new DateTimeImmutable('-5 minutes');
            $closed = [
                'certificateRef' => 'abs:pay-b3-r6-ambig', 'retired' => true, 'egressClosed' => true,
                'effectKind' => 'charge', 'egressFenceRef' => 'fence:1',
                'coverageFrom' => $from->format('Y-m-d H:i:s.uP'), 'coverageThrough' => $through->format('Y-m-d H:i:s.uP'),
                'closedDispatchManifestDigest' => 'sha256:'.hash('sha256', 'manifest:1'),
                'retirementProofDigest' => 'sha256:'.hash('sha256', 'retire:1'),
                'expiresAt' => time() + 300,
            ];
            $identity = [$ambigBinding, 'pay-b3-r6-ambig', $ambigExecId, 'yookassa', 'qual:1'];
            $certificate = new AbsenceCertificate(
                $closed['certificateRef'], $ambigBinding, $ambigExecId, 'yookassa', 'wm:1', $from, $through,
                $closed['closedDispatchManifestDigest'], $closed['retirementProofDigest'], 'fence:1', 'qual:1',
                'edufy-absence-verifier', 'unsigned', new DateTimeImmutable('+5 minutes'),
            );
            $sign = static function (array $changes = []) use ($certificate, $absenceKey): AbsenceCertificate {
                $unsigned = new AbsenceCertificate(...($changes + get_object_vars($certificate)));
                $mac = hash_hmac('sha256', YooKassaAbsenceVerifier::canonicalSigningPayload($unsigned, $unsigned->binding), $absenceKey);

                return new AbsenceCertificate(...(['signatureDigest' => 'hmac-sha256:'.$mac] + get_object_vars($unsigned)));
            };
            $absenceCert = $sign();
            $deny = static function (AbsenceCertificate $invalid) use ($reconciler, $ambigRow): void {
                $result = $reconciler->resolveAmbiguousDispatchOwnership($ambigRow,
                    new ProviderLookupResult(ProviderLookupState::CertifiedAbsent, null, null, $invalid, null, null), true);
                self::assertFalse($result['dispatch_claim_released']);
                self::assertSame('dispatched', $result['outcome']);
            };
            $deny($absenceCert); // No independent retirement dossier.
            $this->writeSignedDossier($dir, $authorityKey, 'closed-dispatch', $identity, ['attemptRef' => 'different'] + $closed);
            $deny($absenceCert);
            foreach (['retired', 'egressClosed'] as $required) {
                $this->writeSignedDossier($dir, $authorityKey, 'closed-dispatch', $identity, [$required => false] + $closed);
                $deny($absenceCert);
            }
            $this->writeSignedDossier($dir, $authorityKey, 'closed-dispatch', $identity, $closed);
            $deny($certificate);
            $deny($sign(['expiresAt' => new DateTimeImmutable('-1 minute')]));
            $deny($sign(['providerReference' => 'unrelated']));
            $deny($sign(['providerNamespace' => 'other']));
            $deny($sign(['egressFenceRef' => 'other']));
            $deny($sign(['coverageFrom' => new DateTimeImmutable('-12 minutes')]));
            self::assertSame(0, $creditNotesSent);
            $releasedOut = $reconciler->resolveAmbiguousDispatchOwnership(
                $ambigRow,
                new ProviderLookupResult(ProviderLookupState::CertifiedAbsent, null, null, $absenceCert, null, null),
                compensateAfterRelease: true,
            );
            self::assertTrue((bool) ($releasedOut['dispatch_claim_released'] ?? false));
            self::assertSame('compensated', $releasedOut['outcome'] ?? null);
            self::assertSame(1, $creditNotesSent);

            // Re-leased dispatch task after explicit release + compensation MUST make ZERO YooKassa calls!
            $ykAfterRelease = 0;
            $ykHttp2 = new Factory;
            $ykHttp2->fake(function () use (&$ykAfterRelease) {
                $ykAfterRelease++;

                return Factory::response(['id' => 'yk_must_not_run', 'status' => 'succeeded'], 200);
            })->preventStrayRequests();
            $this->bootMinimalFacades($ykHttp2, $workerDb);

            $afterRelRustHttp = new Factory;
            $afterRelRustHttp->fake(function ($request) use ($serverPair, $ambigAcqId, $ambigExecId) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '45',
                        'tasks' => [[
                            'task_id' => 'tsk_after_release',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok_rel_1',
                            'authority_epoch' => 1,
                            'payload' => [
                                'acquisition_id' => $ambigAcqId,
                                'operation_kind' => 'charge',
                                'operation_ref' => 'pay-b3-r6-ambig',
                                'execution_id' => $ambigExecId,
                                'provider' => 'yookassa',
                                'amount_minor' => 122000,
                                'currency' => 'RUB',
                            ],
                        ]],
                    ]);
                }
                self::fail('completeHostTask MUST NOT run after explicit dispatch release + compensation');
            })->preventStrayRequests();

            $ticketsAfter = 0;
            $verifiesAfter = 0;
            $writerAfter = $this->issuingWriterAdmission($ticketsAfter, $verifiesAfter);
            $workerAfter = new PullHostSpiWorker(
                execution: new ExecutionTaskClient($this->makeTransport($afterRelRustHttp, $serverPair)),
                config: $config,
                egress: new EdufyDispatchEgress($writerAfter),
                writer: $writerAfter,
                merchantAuthResolver: static fn (): array => ['shopId' => 'shop_1', 'secretKey' => 'sec_1', 'returnUrl' => 'https://edufy.test/r', 'method' => 'bank_card'],
                db: $workerDb,
            );
            $afterStats = $workerAfter->pollOnce($seller);
            self::assertSame(0, $afterStats['completed']);
            self::assertSame(1, $afterStats['failed']);
            self::assertSame(0, $ykAfterRelease);
            self::assertSame(0, $ticketsAfter);

            // Subtest C: Ambiguous resolution discovering verified provider success preserves evidence and refuses compensation!
            $foundAcqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, 'pay-b3-r6-found');
            $foundExecId = BilliumRustPaymentFacade::executionIdFor($foundAcqId, 'pay-b3-r6-found');
            $foundReplay = $ambigReplay;
            $foundReplay['acquisition_id'] = $foundAcqId;
            $foundReplay['payment_ref'] = 'pay-b3-r6-found';
            $foundReplay['execution_id'] = $foundExecId;
            $foundBinding = new FrozenBinding(...(['rootOperationRef' => 'pay-b3-r6-found',
                'businessIntentRef' => 'intent:pay-b3-r6-found'] + get_object_vars($ambigBinding)));
            $foundReplay['dispatch_claim']['execution_id'] = $foundExecId;
            $foundReplay['dispatch_claim']['attempt']['operation_ref'] = 'pay-b3-r6-found';
            $foundReplay['dispatch_claim']['attempt']['binding'] = ExecutionCodec::value($foundBinding);
            $foundReplay['invoice_ref'] = 'invoice:pay-b3-r6-found';
            $workerDb->table('bil_acquisitions')->insert([
                'acquisition_id' => $foundAcqId,
                'seller_ref' => $seller,
                'authority_epoch' => 1,
                'acquisition_kind' => 'acquiring',
                'shadow_only' => 0,
                'order_ref' => 'ord-b3-r6-found',
                'payment_ref' => 'pay-b3-r6-found',
                'state' => 'dispatched',
                'version' => 4,
                'min_required_seq' => 50,
                'invoice_ref' => 'invoice:pay-b3-r6-found',
                'execution_id' => $foundExecId,
                'replay_payload' => json_encode($foundReplay, JSON_THROW_ON_ERROR),
                'created_at' => '2026-12-14 10:00:00+00',
                'updated_at' => '2026-12-14 10:01:00+00',
            ]);
            $foundRow = (array) $reconcilerDb->table('bil_acquisitions')->where('acquisition_id', $foundAcqId)->first();
            $found = $this->authenticatedCharge($credentials, $foundBinding, $foundExecId, 'yk_found_r6');
            $partial = $this->authenticatedCharge($credentials, $foundBinding, $foundExecId, 'yk_found_r6', 1);
            $wrongKey = $this->authenticatedCharge(new EdufyMerchantCredentials(str_repeat('x', 32)), $foundBinding, $foundExecId, 'yk_found_r6');
            $pendingSuccess = new ProviderLookupResult(ProviderLookupState::Pending, $found->evidence, $found->snapshot, null, null, null);
            $oneUnit = new MaterialSnapshot(...(['capturedTotal' => new Money(1, Currency::of('RUB'))] + get_object_vars($found->snapshot)));
            $altered = new ProviderLookupResult(ProviderLookupState::Found, $found->evidence, $oneUnit, null, null, null);
            $foreign = $this->authenticatedCharge($credentials, $foundBinding, 'unrelated', 'yk_found_r6');
            $declined = new MaterialSnapshot(...(['normalizedStatus' => 'declined', 'capturedTotal' => new Money(0, Currency::of('RUB')),
                'operationAmount' => new Money(0, Currency::of('RUB'))] + get_object_vars($found->snapshot)));
            $falseFailure = new ProviderLookupResult(ProviderLookupState::Found, $found->evidence, $declined, null, null, null);
            foreach ([$partial, $altered, $wrongKey, $pendingSuccess, $foreign, $falseFailure] as $mismatch) {
                $rejected = $reconciler->resolveAmbiguousDispatchOwnership($foundRow, $mismatch, true);
                self::assertSame('dispatched', $rejected['outcome']);
                self::assertFalse($rejected['dispatch_claim_released']);
            }
            self::assertSame(1, (int) $workerDb->table('bil_payment_reconcile_projections')
                ->where('operation_ref', 'pay-b3-r6-found')->value('has_open_discrepancy'));
            $checkout = new BilliumRustPaymentFacade(new ReceivablesClient($recTransport), new ExecutionTaskClient($recTransport),
                new ReceiptRecoveryClient($recTransport), $config,
                sellerResolver: static fn () => ['seller_ref' => $seller, 'authority_epoch' => 1], db: $workerDb);
            $status = $checkout->findPaymentByReference('pay-b3-r6-found');
            self::assertNotSame('captured', $status->status);
            self::assertNotSame(122000, $status->capturedMinor);

            $foundOut = $reconciler->resolveAmbiguousDispatchOwnership(
                $foundRow,
                $found,
                compensateAfterRelease: true,
            );
            self::assertFalse((bool) ($foundOut['dispatch_claim_released'] ?? true));
            self::assertSame('succeeded', $foundOut['outcome'] ?? null);
            self::assertSame('provider_execution_exists', $foundOut['deferral_reason'] ?? null);
            self::assertSame(1, $creditNotesSent, 'No additional credit note may be issued when provider execution succeeded');
            $foundAfter = $workerDb->table('bil_acquisitions')->where('acquisition_id', $foundAcqId)->first();
            self::assertSame('succeeded', $foundAfter->state);
            self::assertSame('yk_found_r6', $foundAfter->external_payment_ref);
        } finally {
            foreach (glob($dir.'/*') as $file) {
                unlink($file);
            }
            rmdir($dir);
            @unlink($dbFile);
        }
    }

    private function authenticatedCharge(
        EdufyMerchantCredentials $credentials,
        FrozenBinding $binding,
        string $execution,
        string $id,
        int $captured = 122000,
    ): ProviderLookupResult {
        $digest = AuthorityClaims::bindingDigest($binding);
        $material = [
            'id' => $id, 'operation' => $binding->rootOperationRef, 'kind' => 'charge',
            'reference' => $execution, 'binding' => $digest, 'status' => 'succeeded',
            'amount' => ['currency' => 'RUB', 'value' => '1220.00'], 'paymentStatus' => 'succeeded',
            'paymentAmount' => ['currency' => 'RUB', 'value' => number_format($captured / 100, 2, '.', '')],
        ];
        $evidence = $credentials->evidence($binding->scope, 'yookassa', $binding->merchantAccountRef, 'event:'.$id, $material, 'archive:'.$id);
        $requested = new Money(122000, Currency::of('RUB'));
        $zero = new Money(0, Currency::of('RUB'));
        $snapshot = new MaterialSnapshot(
            $binding->rootOperationRef, EffectKind::Charge, $binding->merchantAccountRef, 'RUB', $requested,
            new Money($captured, Currency::of('RUB')), $zero, $zero, 'succeeded', null, $id, $evidence->payloadDigest,
            [$evidence->evidenceRef], $evidence->receivedAt, $id, $digest, $execution, $requested,
        );

        return new ProviderLookupResult(ProviderLookupState::Found, $evidence, $snapshot, null, null, null);
    }

    public function test_m4b_r6_affirmative_issuance_lost_ack_recovery_and_stale_completion_void_protection(): void
    {
        $db = $this->createSqliteDb();
        $schoolId = '11111111-1111-4111-8111-111111111111';
        $seller = 'seller:school:'.$schoolId;
        $accountRef = 'billing_account:'.$schoolId;
        $dir = sys_get_temp_dir().'/edufy-r6-m4b-'.bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);

        $authorityKey = str_repeat('k', 40);
        file_put_contents($dir.'/billing.authority.key', $authorityKey);
        file_put_contents($dir.'/billing.atol-callback.key', str_repeat('c', 32));

        $prevDeclared = getenv('EDUFY_WIRE_CREDENTIAL_NAMES');
        $prevAtolSecret = getenv('ATOL_R6_CREDENTIAL');
        $atolSecret = json_encode([
            'atolLogin' => 'atol_login',
            'atolPassword' => 'atol_pass',
            'atolGroup' => 'group_1',
            'companyEmail' => 'fiscal@edufy.test',
            'paymentAddress' => 'https://edufy.test',
            'sno' => 'osn',
        ], JSON_THROW_ON_ERROR);
        putenv('EDUFY_WIRE_CREDENTIAL_NAMES=ATOL_R6_CREDENTIAL');
        putenv('ATOL_R6_CREDENTIAL='.$atolSecret);

        try {
            $db->table('bil_legal_entities')->insert([
                'id' => 'le-r6-1',
                'owner_type' => 'school',
                'owner_id' => $schoolId,
                'status' => 'verified',
                'legal_name' => 'OOO R6 School',
                'inn' => '7701234567',
                'kpp' => '770101001',
                'tax_regime' => 'osno',
            ]);
            $db->table('bil_billing_profiles')->insert([
                'id' => 'bp-r6-1',
                'legal_entity_id' => 'le-r6-1',
                'billium_account_ref' => $accountRef,
                'contact_email' => 'buyer@edufy.test',
                'is_default' => 1,
            ]);

            $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x59", 32));
            $config = new EdufyBilliumRustConfig(
                engine: EdufyBilliumRustConfig::ENGINE_RUST,
                installationRef: 'edufy-test',
                environment: 'test',
                outgoingEnabled: true,
                sellerEpochs: [$seller => 1],
                filesActorCredential: 'actor-cred-r6',
            );
            $credentials = new EdufyMerchantCredentials(str_repeat('e', 32));
            $egress = new EdufyDispatchEgress($this->noopWriterAdmission());
            $atolDriver = PullHostSpiWorker::createRustFiscalDriver($egress, $credentials, $config, $db);

            $scope = new ExecutionScope('edufy-test', $seller, 'test', 'checkout');
            $atolSecretRef = new SecretRef('secret://edufy/atol/r6');
            $atolRevision = new MerchantRevision(
                revisionRef: 'rev:atol:r6',
                scope: $scope,
                merchantAccountRef: 'macc:atol:r6',
                providerId: 'atol',
                driverId: 'atol',
                driverContractVersion: 'atol.v5',
                capabilitySnapshotRef: 'cap:atol:r6',
                capabilityDigest: hash('sha256', 'atol.v5:macc:atol:r6'),
                credentialRef: $atolSecretRef,
                credentialVersionRef: 'v1',
                currencyCodes: ['RUB'],
                digest: hash('sha256', 'rev:atol:r6'),
                createdAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
                policy: new MerchantRevisionPolicy(new DateTimeImmutable('2026-12-14T10:00:00Z'), null, null, 'atol.v5', 'wh:atol', 'cont:1', 'settle:1', 'mandate:1'),
            );
            $merchants = new readonly class($atolRevision) implements MerchantRegistry
            {
                public function __construct(private MerchantRevision $atolRev) {}

                public function forAdmission(ExecutionScope $scope, string $revisionRef): MerchantRevision
                {
                    return $this->atolRev;
                }

                public function historical(ExecutionScope $scope, string $operationRef): MerchantRevision
                {
                    return $this->atolRev;
                }

                public function capabilities(string $snapshotRef): CapabilitySnapshot
                {
                    throw new \LogicException('unused');
                }

                public function byRevision(ExecutionScope $scope, string $revisionRef): MerchantRevision
                {
                    return $this->atolRev;
                }

                public function active(ExecutionScope $scope, string $driverId): MerchantRevision
                {
                    return $this->atolRev;
                }

                public function recordRevision(TransactionContext $ctx, MerchantRevision $revision, CapabilitySnapshot $capabilities): void
                {
                    throw new \LogicException('unused');
                }
            };
            foreach (['new', 'refund', 'lookup'] as $purpose) {
                $this->writeSignedDossier($dir, $authorityKey, 'credential', [
                    $atolRevision->scope, $atolRevision->revisionRef, $atolRevision->merchantAccountRef,
                    $atolRevision->credentialVersionRef, $atolRevision->credentialRef->locator, $purpose,
                ], ['expiresAt' => time() + 3600, 'continuityProofRef' => 'proof:atol:r6:'.$purpose]);
                $this->writeSignedDossier($dir, $authorityKey, 'material', [
                    $atolRevision->credentialRef->locator, $atolRevision->merchantAccountRef, $atolRevision->credentialVersionRef,
                    $purpose, 'proof:atol:r6:'.$purpose,
                ], ['expiresAt' => time() + 3600, 'credentialName' => 'ATOL_R6_CREDENTIAL', 'credentialDigest' => hash('sha256', $atolSecret)]);
            }

            $seedExecutedAcquisition = function (string $payRef, bool $pending = false) use (
                $db, $seller, $accountRef, $dir, $authorityKey, $scope, $config, $credentials, $serverPair,
            ): array {
                $acqId = BilliumRustPaymentFacade::acquisitionIdFor($seller, $payRef);
                $execId = BilliumRustPaymentFacade::executionIdFor($acqId, $payRef);
                $frozenBinding = [
                    'execution_profile' => 'remote-billium',
                    'business_intent_ref' => 'intent:'.$payRef,
                    'root_operation_ref' => $payRef,
                    'merchant_revision_ref' => 'rev:yk:r6',
                    'merchant_account_ref' => 'macc:yk:r6',
                    'driver_id' => 'yookassa',
                    'driver_contract_version' => 'yookassa.v1',
                    'capability_digest' => hash('sha256', 'yookassa.v1:macc:yk:r6'),
                    'semantic_digest' => hash('sha256', 'sem:'.$payRef),
                    'canonicalization_version' => 'edufy.v1',
                    'collection_authorization_ref' => null,
                    'source_context' => 'checkout',
                ];
                $bindingObj = new FrozenBinding(
                    scope: $scope,
                    executionProfile: $frozenBinding['execution_profile'],
                    businessIntentRef: $frozenBinding['business_intent_ref'],
                    rootOperationRef: $frozenBinding['root_operation_ref'],
                    merchantRevisionRef: $frozenBinding['merchant_revision_ref'],
                    merchantAccountRef: $frozenBinding['merchant_account_ref'],
                    driverId: $frozenBinding['driver_id'],
                    driverContractVersion: $frozenBinding['driver_contract_version'],
                    capabilityDigest: $frozenBinding['capability_digest'],
                    semanticDigest: $frozenBinding['semantic_digest'],
                    canonicalizationVersion: $frozenBinding['canonicalization_version'],
                    collectionAuthorizationRef: null,
                    sourceContext: $frozenBinding['source_context'],
                );
                $this->writeSignedDossier($dir, $authorityKey, 'payment', [$bindingObj, $payRef], [
                    'expiresAt' => time() + 3600,
                    'legalDocumentRef' => 'legal:'.$payRef,
                ]);
                $replay = [
                    'acquisition_id' => $acqId,
                    'acquisition_kind' => 'acquiring',
                    'seller_ref' => $seller,
                    'authority_epoch' => 1,
                    'billing_account_ref' => $accountRef,
                    'order_ref' => 'ord-'.$payRef,
                    'order_number' => 'ORD-'.strtoupper($payRef),
                    'payment_ref' => $payRef,
                    'obligation_ref' => 'debt:'.$payRef,
                    'invoice_ref' => 'invoice:'.$payRef,
                    'legal_document_ref' => 'legal:'.$payRef,
                    'intent_ref' => 'intent:'.$payRef,
                    'execution_id' => $execId,
                    'provider' => 'yookassa',
                    'amount_minor' => 122000,
                    'tax_minor' => 22000,
                    'currency' => 'RUB',
                    'placed_at' => '2026-12-14T10:00:00Z',
                    'approved_snapshot_digest' => 'sha256:'.hash('sha256', 'snap:'.$payRef),
                    'seller_snapshot' => ['legalName' => 'OOO R6 School', 'taxId' => '7701234567', 'kpp' => '770101001'],
                    'buyer_snapshot' => ['legalName' => 'Student Buyer', 'email' => 'buyer@edufy.test'],
                    'tax_snapshot' => [
                        'taxPolicyVersion' => 'ru.vat.2026',
                        'lines' => [[
                            'lineRef' => 'line-1',
                            'taxCode' => 'RU_VAT_22',
                            'netMinor' => 100000,
                            'taxMinor' => 22000,
                            'grossMinor' => 122000,
                        ]],
                    ],
                    'terms_snapshot' => ['billingAccountRef' => $accountRef, 'reportingPeriodEnd' => '2026-12-31'],
                    'lines' => [[
                        'id' => 'line-1',
                        'component' => 'course',
                        'name' => 'Online Course',
                        'quantity' => 1,
                        'total' => 122000,
                        'tax' => 22000,
                    ]],
                    'verified_dispatch' => [
                        'external_payment_ref' => 'yk_'.$payRef,
                        'execution_id' => $execId,
                        'provider_status' => 'succeeded',
                        'verified_amount_minor' => 122000,
                        'verified_currency' => 'RUB',
                        'provider_evidence_digest' => hash('sha256', 'yk_'.$payRef),
                        'frozen_binding' => $frozenBinding,
                    ],
                ];
                if ($pending) {
                    $replay['dispatch_claim'] = ['status' => 'active', 'execution_id' => $execId, 'task_id' => 'tsk_pending'];
                    $replay['verified_dispatch']['provider_status'] = 'pending';
                    $replay['verified_dispatch']['merchant_binding'] = PullHostSpiWorker::merchantBindingFields($bindingObj);
                    $replay['verified_dispatch']['confirmation_url'] = 'https://edufy.test/confirm';
                }
                $db->table('bil_acquisitions')->insert([
                    'acquisition_id' => $acqId,
                    'seller_ref' => $seller,
                    'authority_epoch' => 1,
                    'acquisition_kind' => 'acquiring',
                    'shadow_only' => 0,
                    'order_ref' => 'ord-'.$payRef,
                    'payment_ref' => $payRef,
                    'state' => $pending ? 'dispatched' : 'succeeded',
                    'version' => 5,
                    'min_required_seq' => 75,
                    'invoice_ref' => 'invoice:'.$payRef,
                    'execution_id' => $execId,
                    'external_payment_ref' => 'yk_'.$payRef,
                    'replay_payload' => json_encode($replay, JSON_THROW_ON_ERROR),
                    'created_at' => '2026-12-14 10:00:00+00',
                    'updated_at' => '2026-12-14 10:00:00+00',
                ]);

                if ($pending) {
                    $transport = $this->makeTransport((new Factory)->preventStrayRequests(), $serverPair);
                    $reconciler = new AcquisitionSagaReconciler(new ReceivablesClient($transport),
                        new ExecutionTaskClient($transport), new ReceiptRecoveryClient($transport), $config,
                        db: $db, credentials: $credentials);
                    $query = $db->table('bil_acquisitions')->where('acquisition_id', $acqId);
                    $outcome = $reconciler->resolveAmbiguousDispatchOwnership((array) $query->first(),
                        $this->authenticatedCharge($credentials, $bindingObj, $execId, 'yk_'.$payRef));
                    self::assertSame('succeeded', $outcome['outcome']);
                    $after = BilliumRustPaymentFacade::decodeReplayPayload($query->first()->replay_payload);
                    foreach (['frozen_binding', 'merchant_binding', 'confirmation_url'] as $field) {
                        self::assertSame($replay['verified_dispatch'][$field], $after['verified_dispatch'][$field]);
                    }
                }

                return [
                    'receipt' => ['invoiceRef' => 'invoice:'.$payRef, 'invoiceNo' => 'ORD-'.strtoupper($payRef), 'legalDocumentRef' => 'legal:'.$payRef],
                    'invoice' => ['invoiceRef' => 'invoice:'.$payRef, 'billingAccountRef' => $accountRef, 'lines' => [['taxMinor' => 22000]]],
                    'obligation' => ['obligationRef' => 'debt:'.$payRef, 'billingAccountRef' => $accountRef, 'componentRef' => 'course', 'money' => ['currency' => 'RUB', 'minor' => '122000']],
                ];
            };

            $makeVault = function (): HttpDocumentVaultClient {
                $mock = new MockHandler([
                    function ($request) {
                        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                        $bytes = base64_decode((string) ($body['payload']['content_base64'] ?? ''), true);

                        return new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode([
                            'operation_id' => $body['operation_id'],
                            'status' => 'done',
                            'revision' => 1,
                            'data' => ['result' => [
                                'drive_id' => '66666666-6666-4666-8666-666666666666',
                                'node_id' => '44444444-4444-4444-8444-444444444444',
                                'file_id' => '77777777-7777-4777-8777-777777777777',
                                'revision_id' => '55555555-5555-4555-8555-555555555555',
                                'blob_ref' => 'vaulter:55555555-5555-4555-8555-555555555555',
                                'sha256' => hash('sha256', (string) $bytes),
                                'size_bytes' => strlen((string) $bytes),
                                'encrypted' => true,
                                'scan_status' => 'clean',
                                'legal_hold_id' => '88888888-8888-4888-8888-888888888888',
                                'effective_hold_until' => '2032-01-01T00:00:00Z',
                                'statutory_floor_until' => '2032-01-01T00:00:00Z',
                            ]],
                        ], JSON_THROW_ON_ERROR));
                    },
                ]);

                return new HttpDocumentVaultClient(
                    endpoint: static fn (): OwnerEndpoint => new OwnerEndpoint('commerce', 'files', 'http://files.internal', str_repeat('a', 40), testing: true),
                    catalog: new ContractCatalog(dirname(__DIR__, 5).'/contracts'),
                    transport: new Client(['handler' => HandlerStack::create($mock)]),
                );
            };

            $atolCalls = [];
            $atolHttp = new Factory;
            $atolHttp->fake(function ($request) use (&$atolCalls) {
                $atolCalls[] = $request->method().' '.$request->url();
                if (str_ends_with($request->url(), '/getToken')) {
                    return Factory::response(['token' => 'atol_tok_r6'], 200);
                }
                if (str_ends_with($request->url(), '/group_1/sell')) {
                    return Factory::response([
                        'uuid' => 'atol-uuid-r6-1',
                        'status' => 'done',
                        'payload' => ['fiscal_document_number' => 777888],
                    ], 200);
                }
                self::fail('Unexpected ATOL URL: '.$request->url());
            })->preventStrayRequests();
            $this->bootMinimalFacades($atolHttp, $db, ['edufy-billing-host.execution.directory' => $dir]);

            $runFiscal = function (string $payRef, ?Factory $docHttp = null) use ($serverPair, $config, $egress, $atolDriver, $credentials, $merchants, $db, $seller): array {
                $rustHttp = new Factory;
                $rustHttp->fake(function ($request) use ($serverPair, $payRef) {
                    $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                    $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                    if ($body['command']['operation'] === 'leaseHostTasks') {
                        return $this->signedJson($serverPair, [
                            'seller_ref' => $envelope['seller_ref'],
                            'journal_seq' => '80',
                            'tasks' => [[
                                'task_id' => 'tsk_fisc_'.$payRef,
                                'kind' => 'fiscalize',
                                'lease_token' => 'tok_f_'.$payRef,
                                'authority_epoch' => 1,
                                'payload' => [
                                    'external_id' => 'ext-'.$payRef,
                                    'operation_ref' => $payRef,
                                    'receipt_kind' => 'sale',
                                    'amount_minor' => 122000,
                                    'currency' => 'RUB',
                                    'merchant_revision_ref' => 'rev:atol:r6',
                                ],
                            ]],
                        ]);
                    }

                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '81',
                        'task_id' => $body['command']['input']['task_id'],
                        'state' => 'completed',
                    ]);
                })->preventStrayRequests();

                $worker = new PullHostSpiWorker(
                    execution: new ExecutionTaskClient($this->makeTransport($rustHttp, $serverPair)),
                    config: $config,
                    egress: $egress,
                    fiscalDriver: $atolDriver,
                    credentials: $credentials,
                    merchants: $merchants,
                    db: $db,
                    documents: $docHttp !== null ? new DocumentsClient($this->makeTransport($docHttp, $serverPair)) : null,
                );

                return $worker->pollOnce($seller);
            };

            // Scenario 1 (M4b.1-A): Signed render completion WITHOUT `state` field -> MUST NOT default to completed,
            // MUST NOT mark `issued`, and MUST execute ZERO ATOL calls!
            $pNoState = $seedExecutedAcquisition('pay-r6-nostate');
            $noStateHttp = new Factory;
            $noStateHttp->fake(function ($request) use ($serverPair, $pNoState) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '78',
                        'tasks' => [[
                            'task_id' => 'tsk_r_nostate',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_ns',
                            'authority_epoch' => 1,
                            'journal_seq' => '78',
                            'payload' => $pNoState,
                        ]],
                    ]);
                }

                // Intentionally OMIT `state` from signed completion response!
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '79',
                    'task_id' => 'tsk_r_nostate',
                ]);
            })->preventStrayRequests();
            $noStateTransport = $this->makeTransport($noStateHttp, $serverPair);
            $noStateStats = (new PullHostSpiWorker(
                execution: new ExecutionTaskClient($noStateTransport),
                config: $config,
                vault: $makeVault(),
                db: $db,
                documents: new DocumentsClient($noStateTransport),
            ))->pollOnce($seller);
            self::assertSame(0, $noStateStats['completed']);
            self::assertSame(1, $noStateStats['failed']);
            $projNoState = $db->table('bil_document_projections')->where('legal_document_ref', 'legal:pay-r6-nostate')->first();
            self::assertSame('rendered', $projNoState->status);
            $fiscNoState = $runFiscal('pay-r6-nostate');
            self::assertSame(0, $fiscNoState['completed']);
            self::assertSame([], $atolCalls, 'Missing completion state MUST produce ZERO ATOL calls');

            // Scenario 2 (M4b.1-B): Completed render task WITHOUT `caps.documents` (`listLegalDocuments` -> 403 operation_denied)
            // -> MUST NOT promote to `issued` and MUST execute ZERO ATOL calls!
            $pNoCaps = $seedExecutedAcquisition('pay-r6-nocaps');
            $noCapsHttp = new Factory;
            $noCapsHttp->fake(function ($request) use ($serverPair, $pNoCaps) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if (($body['query']['operation'] ?? null) === 'listLegalDocuments') {
                    return $this->signedJson(
                        $serverPair,
                        ['code' => 'operation_denied', 'title' => 'Forbidden', 'detail' => 'documents capability disabled', 'status' => 403],
                        status: 403,
                        contentType: 'application/problem+json',
                    );
                }
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '78',
                        'tasks' => [[
                            'task_id' => 'tsk_r_nocaps',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_nc',
                            'authority_epoch' => 1,
                            'journal_seq' => '78',
                            'payload' => $pNoCaps,
                        ]],
                    ]);
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '79',
                    'task_id' => 'tsk_r_nocaps',
                    'state' => 'completed',
                ]);
            })->preventStrayRequests();
            $noCapsTransport = $this->makeTransport($noCapsHttp, $serverPair);
            $noCapsStats = (new PullHostSpiWorker(
                execution: new ExecutionTaskClient($noCapsTransport),
                config: $config,
                vault: $makeVault(),
                db: $db,
                documents: new DocumentsClient($noCapsTransport),
            ))->pollOnce($seller);
            self::assertSame(1, $noCapsStats['completed']);
            self::assertFalse((bool) ($noCapsStats['tasks'][0]['document_issued'] ?? true));
            $projNoCaps = $db->table('bil_document_projections')->where('legal_document_ref', 'legal:pay-r6-nocaps')->first();
            self::assertSame('rendered', $projNoCaps->status);
            $fiscNoCaps = $runFiscal('pay-r6-nocaps', $noCapsHttp);
            self::assertSame(0, $fiscNoCaps['completed']);
            self::assertSame([], $atolCalls, 'Render completion without documents capability MUST produce ZERO ATOL calls');

            // Scenario 3 (M4b.1-C): Remote completion committed at seq 79 with acknowledgement LOST (transport failure).
            // During outage projection stays `rendered` (0 ATOL calls); once Rust documents stream is reachable,
            // fiscal reconciliation recovers `issued` at seq 79 and ATOL sale executes cleanly!
            $pLostAck = $seedExecutedAcquisition('pay-r6-lostack', pending: true);
            $lostAckHttp = new Factory;
            $lostAckHttp->fake(function ($request) use ($serverPair, $pLostAck) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if (($body['query']['operation'] ?? null) === 'listLegalDocuments') {
                    throw new ConnectionException('Network still down during immediate probe');
                }
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '78',
                        'tasks' => [[
                            'task_id' => 'tsk_r_lostack',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_la',
                            'authority_epoch' => 1,
                            'journal_seq' => '78',
                            'payload' => $pLostAck,
                        ]],
                    ]);
                }
                throw new ConnectionException('Lost render completion acknowledgement');
            })->preventStrayRequests();
            $lostAckTransport = $this->makeTransport($lostAckHttp, $serverPair);
            $lostAckStats = (new PullHostSpiWorker(
                execution: new ExecutionTaskClient($lostAckTransport),
                config: $config,
                vault: $makeVault(),
                db: $db,
                documents: new DocumentsClient($lostAckTransport),
            ))->pollOnce($seller);
            self::assertSame(0, $lostAckStats['completed']);
            self::assertSame(1, $lostAckStats['failed']);
            self::assertTrue((bool) ($lostAckStats['tasks'][0]['completion_uncertain'] ?? false));
            $projLostBefore = $db->table('bil_document_projections')->where('legal_document_ref', 'legal:pay-r6-lostack')->first();
            self::assertSame('rendered', $projLostBefore->status);
            self::assertSame(78, (int) $projLostBefore->source_seq);

            // While documents stream is still empty (uncommitted), fiscalize makes 0 ATOL calls:
            $emptyDocsHttp = new Factory;
            $emptyDocsHttp->fake(function ($request) use ($serverPair) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);

                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '78', 'documents' => []]);
            })->preventStrayRequests();
            $fiscBeforeRecovery = $runFiscal('pay-r6-lostack', $emptyDocsHttp);
            self::assertSame(0, $fiscBeforeRecovery['completed']);
            self::assertSame([], $atolCalls);

            // Now Rust's `listLegalDocuments` returns the committed seq-79 issuance -> recovered & ATOL sale succeeds!
            $recoveredDocsHttp = new Factory;
            $recoveredDocsHttp->fake(function ($request) use ($serverPair, $accountRef) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '79',
                    'documents' => [[
                        'tenant_id' => 'edufy',
                        'installation_ref' => 'edufy-test',
                        'environment' => 'test',
                        'seller_ref' => $envelope['seller_ref'],
                        'accountRef' => $accountRef,
                        'documentType' => 'invoice',
                        'legalDocumentRef' => 'legal:pay-r6-lostack',
                        'economicRef' => 'invoice:pay-r6-lostack',
                        'journal_seq' => '79',
                    ]],
                ]);
            })->preventStrayRequests();
            $fiscAfterRecovery = $runFiscal('pay-r6-lostack', $recoveredDocsHttp);
            self::assertSame(1, $fiscAfterRecovery['completed'], json_encode($fiscAfterRecovery['tasks']));
            $projLostAfter = $db->table('bil_document_projections')->where('legal_document_ref', 'legal:pay-r6-lostack')->first();
            self::assertSame('issued', $projLostAfter->status);
            self::assertSame(79, (int) $projLostAfter->source_seq);
            self::assertSame(['POST https://testonline.atol.ru/possystem/v5/getToken', 'POST https://testonline.atol.ru/possystem/v5/group_1/sell'], $atolCalls);

            // Also verify standalone `reconcileRenderedDocuments()` recovers stranded rendered projections!
            $db->table('bil_document_projections')->insert([
                'seller_ref' => $seller,
                'legal_document_ref' => 'legal:pay-r6-standalone',
                'billing_account_ref' => $accountRef,
                'economic_ref' => 'invoice:pay-r6-standalone',
                'document_type' => 'invoice',
                'status' => 'rendered',
                'currency' => 'RUB',
                'total_minor' => 122000,
                'source_seq' => 78,
                'updated_at' => '2026-12-14 10:00:00+00',
            ]);
            $standaloneHttp = new Factory;
            $standaloneHttp->fake(function ($request) use ($serverPair, $accountRef) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                $docRef = (string) ($body['query']['input']['filters']['legalDocumentRef'] ?? '');
                if ($docRef === 'legal:pay-r6-standalone') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '82',
                        'documents' => [[
                            'tenant_id' => 'edufy',
                            'installation_ref' => 'edufy-test',
                            'environment' => 'test',
                            'seller_ref' => $envelope['seller_ref'],
                            'accountRef' => $accountRef,
                            'documentType' => 'invoice',
                            'legalDocumentRef' => 'legal:pay-r6-standalone',
                            'economicRef' => 'invoice:pay-r6-standalone',
                            'journal_seq' => '82',
                        ]],
                    ]);
                }

                return $this->signedJson($serverPair, ['seller_ref' => $envelope['seller_ref'], 'journal_seq' => '82', 'documents' => []]);
            })->preventStrayRequests();
            $standaloneTransport = $this->makeTransport($standaloneHttp, $serverPair);
            $recSummary = (new PullHostSpiWorker(
                execution: new ExecutionTaskClient($standaloneTransport),
                config: $config,
                db: $db,
                documents: new DocumentsClient($standaloneTransport),
            ))->reconcileRenderedDocuments($seller);
            self::assertSame(1, $recSummary['promoted']);
            $projStandalone = $db->table('bil_document_projections')->where('legal_document_ref', 'legal:pay-r6-standalone')->first();
            self::assertSame('issued', $projStandalone->status);
            self::assertSame(82, (int) $projStandalone->source_seq);

            // Scenario 4 (M4b.2): Sequence-90 `voided` projection arrives BEFORE delayed sequence-79 render completion
            // -> document MUST remain `voided` at sequence 90 with ZERO ATOL calls, and a later render lease at seq 95
            // MUST NOT overwrite the terminal `voided` status!
            $atolCalls = [];
            $pVoided = $seedExecutedAcquisition('pay-r6-voided');
            $voidedHttp = new Factory;
            $voidedHttp->fake(function ($request) use ($serverPair, $pVoided, $db, $seller, $accountRef) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if (($body['query']['operation'] ?? null) === 'listLegalDocuments') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '79',
                        'documents' => [[
                            'tenant_id' => 'edufy',
                            'installation_ref' => 'edufy-test',
                            'environment' => 'test',
                            'seller_ref' => $envelope['seller_ref'],
                            'accountRef' => $accountRef,
                            'documentType' => 'invoice',
                            'legalDocumentRef' => 'legal:pay-r6-voided',
                            'economicRef' => 'invoice:pay-r6-voided',
                            'journal_seq' => '79',
                        ]],
                    ]);
                }
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '78',
                        'tasks' => [[
                            'task_id' => 'tsk_r_voided',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_vd',
                            'authority_epoch' => 1,
                            'journal_seq' => '78',
                            'payload' => $pVoided,
                        ]],
                    ]);
                }
                // Simulate concurrent authoritative `voided` projection at seq 90 arriving while awaiting completion!
                $db->table('bil_document_projections')
                    ->where('seller_ref', $seller)
                    ->where('legal_document_ref', 'legal:pay-r6-voided')
                    ->update(['status' => 'voided', 'source_seq' => 90]);

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '79',
                    'task_id' => 'tsk_r_voided',
                    'state' => 'completed',
                ]);
            })->preventStrayRequests();
            $voidedTransport = $this->makeTransport($voidedHttp, $serverPair);
            $voidedStats = (new PullHostSpiWorker(
                execution: new ExecutionTaskClient($voidedTransport),
                config: $config,
                vault: $makeVault(),
                db: $db,
                documents: new DocumentsClient($voidedTransport),
            ))->pollOnce($seller);
            self::assertSame(1, $voidedStats['completed']);
            self::assertFalse((bool) ($voidedStats['tasks'][0]['document_issued'] ?? true));

            $projVoided = $db->table('bil_document_projections')->where('legal_document_ref', 'legal:pay-r6-voided')->first();
            self::assertSame('voided', $projVoided->status, 'Stale seq-79 completion MUST NOT resurrect seq-90 voided document');
            self::assertSame(90, (int) $projVoided->source_seq);

            // Also verify a later render lease at seq 95 MUST NOT overwrite terminal `voided` in preliminary writer!
            $laterLeaseHttp = new Factory;
            $laterLeaseHttp->fake(function ($request) use ($serverPair, $pVoided, $accountRef) {
                $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
                $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
                if (($body['query']['operation'] ?? null) === 'listLegalDocuments') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '96',
                        'documents' => [[
                            'tenant_id' => 'edufy',
                            'installation_ref' => 'edufy-test',
                            'environment' => 'test',
                            'seller_ref' => $envelope['seller_ref'],
                            'accountRef' => $accountRef,
                            'documentType' => 'invoice',
                            'legalDocumentRef' => 'legal:pay-r6-voided',
                            'economicRef' => 'invoice:pay-r6-voided',
                            'journal_seq' => '96',
                        ]],
                    ]);
                }
                if ($body['command']['operation'] === 'leaseHostTasks') {
                    return $this->signedJson($serverPair, [
                        'seller_ref' => $envelope['seller_ref'],
                        'journal_seq' => '95',
                        'tasks' => [[
                            'task_id' => 'tsk_r_voided_late',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_vd_late',
                            'authority_epoch' => 1,
                            'journal_seq' => '95',
                            'payload' => $pVoided,
                        ]],
                    ]);
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '96',
                    'task_id' => 'tsk_r_voided_late',
                    'state' => 'completed',
                ]);
            })->preventStrayRequests();
            $laterTransport = $this->makeTransport($laterLeaseHttp, $serverPair);
            (new PullHostSpiWorker(
                execution: new ExecutionTaskClient($laterTransport),
                config: $config,
                vault: $makeVault(),
                db: $db,
                documents: new DocumentsClient($laterTransport),
            ))->pollOnce($seller);
            $projVoidedAfterLate = $db->table('bil_document_projections')->where('legal_document_ref', 'legal:pay-r6-voided')->first();
            self::assertSame('voided', $projVoidedAfterLate->status, 'Later render lease MUST NOT overwrite terminal voided document');
            self::assertSame(90, (int) $projVoidedAfterLate->source_seq);

            $fiscVoided = $runFiscal('pay-r6-voided', $voidedHttp);
            self::assertSame(0, $fiscVoided['completed']);
            self::assertSame([], $atolCalls, 'Voided document MUST produce ZERO ATOL calls');
        } finally {
            putenv($prevDeclared === false ? 'EDUFY_WIRE_CREDENTIAL_NAMES' : 'EDUFY_WIRE_CREDENTIAL_NAMES='.$prevDeclared);
            putenv($prevAtolSecret === false ? 'ATOL_R6_CREDENTIAL' : 'ATOL_R6_CREDENTIAL='.$prevAtolSecret);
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

    private static function deferredCaller(?CallerContext &$context): Closure
    {
        return static function () use (&$context): Caller {
            return ($context ?? throw new \LogicException('Caller context is not ready.'))->current();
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

                return new FrameToken;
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
        $app = new Application;
        $app->instance('env', 'testing');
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
     * @param  array<string, mixed>  $payload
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

    private function createSqliteDb(string $database = ':memory:'): SQLiteConnection
    {
        $pdo = new PDO('sqlite:'.$database);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        if ($database !== ':memory:') {
            $pdo->exec('PRAGMA busy_timeout = 5000;');
        }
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

        return new SQLiteConnection($pdo, $database, '', ['driver' => 'sqlite']);
    }

    private function openSqliteConnection(string $database): SQLiteConnection
    {
        $pdo = new PDO('sqlite:'.$database);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 5000;');

        return new SQLiteConnection($pdo, $database, '', ['driver' => 'sqlite']);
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
