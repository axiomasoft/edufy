<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Infrastructure\Billium\Fiscal\AtolFiscalDriver;
use Billing\Infrastructure\Billium\Fiscal\EdufyFiscalPolicySelector;
use Billing\Infrastructure\Billium\Payments\BankTransferPaymentDriver;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyExecutionReadiness;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billing\Infrastructure\Billium\Payments\YooKassaAbsenceEvidenceCollector;
use Billing\Infrastructure\Billium\Payments\YooKassaAbsenceVerifier;
use Billing\Infrastructure\Billium\Payments\YooKassaPaymentDriver;
use Billing\Infrastructure\Providers\BillingObservationTransport;
use Billing\Presentation\Http\PaymentWebhookController;
use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Data\Money;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Core\Configuration\BilliumOptions;
use Billium\Core\Contracts\Modules\ModuleRegistry;
use Billium\Core\Contracts\Runner\OperationRunner;
use Billium\Core\Contracts\Runner\TransactionContext;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Data\Runner\OperationSpec;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Data\Runtime\FactualCommandBinding;
use Billium\Core\Data\Runtime\FinancialScope;
use Billium\Core\Enums\Modules\ModuleOperationClass;
use Billium\Core\Enums\Runtime\FinancialMode;
use Billium\Core\Tests\Support\FixedSessionAdmission;
use Billium\Core\Tests\Support\SimulatedFinancialAuthorityEvidence;
use Billium\Documents\Contracts\LegalDocumentQueries;
use Billium\Documents\Data\LegalDocumentView;
use Billium\Documents\Enums\DocumentType;
use Billium\Documents\Enums\LegalDocumentStatus;
use Billium\Execution\Contracts\AdapterQualification;
use Billium\Execution\Contracts\AttemptWorker;
use Billium\Execution\Contracts\DispatchEgress;
use Billium\Execution\Contracts\EvidenceReducer;
use Billium\Execution\Contracts\ExecutionOriginResolver;
use Billium\Execution\Contracts\ExecutionReadiness;
use Billium\Execution\Contracts\ExecutionStore;
use Billium\Execution\Contracts\Fiscal\FiscalDrivers;
use Billium\Execution\Contracts\Fiscal\FiscalOrchestrator;
use Billium\Execution\Contracts\MerchantCredentials;
use Billium\Execution\Contracts\MerchantRegistry;
use Billium\Execution\Contracts\PaymentDrivers;
use Billium\Execution\Contracts\ProviderAbsenceVerifier;
use Billium\Execution\Contracts\RefundCommands;
use Billium\Execution\Contracts\RootPaymentCommands;
use Billium\Execution\Contracts\WriterAdmission;
use Billium\Execution\Data\AbsenceCertificate;
use Billium\Execution\Data\AttemptRecord;
use Billium\Execution\Data\CapabilityDetails;
use Billium\Execution\Data\CapabilitySnapshot;
use Billium\Execution\Data\DispatchDecision;
use Billium\Execution\Data\DispatchRequest;
use Billium\Execution\Data\DriverRequest;
use Billium\Execution\Data\ExecutionScope;
use Billium\Execution\Data\Fiscal\FiscalCorrectionRequest;
use Billium\Execution\Data\FrozenBinding;
use Billium\Execution\Data\LookupRequest;
use Billium\Execution\Data\MerchantRevision;
use Billium\Execution\Data\MerchantRevisionPolicy;
use Billium\Execution\Data\OperationRecord;
use Billium\Execution\Data\OriginDecision;
use Billium\Execution\Data\SecretRef;
use Billium\Execution\Enums\AttemptState;
use Billium\Execution\Enums\CaptureMode;
use Billium\Execution\Enums\EffectKind;
use Billium\Execution\Enums\Fiscal\FiscalIntentState;
use Billium\Execution\Enums\Fiscal\FiscalOperationKind;
use Billium\Execution\Enums\Fiscal\FiscalReceiptKind;
use Billium\Execution\Enums\Fiscal\FiscalRoute;
use Billium\Execution\Enums\NamespaceState;
use Billium\Execution\Enums\ProviderEvidenceMode;
use Billium\Execution\Enums\ProviderLookupState;
use Billium\Execution\Enums\QualificationMode;
use Billium\Execution\Internal\Authority\AuthorityClaims;
use Billium\Execution\Internal\Identity\PaymentIdentity;
use Billium\Execution\Internal\Merchants\DatabaseMerchantRegistry;
use Billium\Ledger\Contracts\Ledger;
use Billium\Ledger\Contracts\LedgerQueries;
use Billium\Ledger\Data\Invoices\CreateInvoice;
use Billium\Ledger\Data\Invoices\InvoiceLineInput;
use Billium\Ledger\Data\Invoices\IssueInvoice;
use Billium\Ledger\Data\Obligations\RecordObligation;
use Billium\Ledger\Data\Runtime\BillingAccountScope;
use Billium\Ledger\Data\Settlements\DeclareSettlementIntent;
use Billium\Platform\Contracts\Installation\Installation;
use Billium\Platform\Data\Installation\PlatformReceipt;
use Billium\Platform\Internal\CommandOutbox\CommandOutboxRelay;
use Billium\Platform\Internal\EventContracts\DatabaseEventContractRegistrar;
use Composer\InstalledVersions;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

require_once __DIR__.'/BilliumSchemaGrantsAndRlsTest.php';

final class BilliumPaymentAndFiscalExecutionTest extends TestCase
{
    private string $directory;

    private ExecutionScope $scope;

    private Money $amount;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/p53-'.bin2hex(random_bytes(10));
        mkdir($this->directory, 0700);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->directory));
        foreach (['authority', 'dispatch', 'absence', 'evidence', 'atol-callback'] as $name) {
            file_put_contents($this->directory.'/billing.'.$name.'.key', str_repeat($name, 32));
        }
        $installation = 'p53-'.bin2hex(random_bytes(8));
        $this->scope = new ExecutionScope($installation, 'seller:'.$installation, 'test', $installation.'-checkout');
        config(['billium.installation_ref' => $this->scope->installationRef,
            'edufy-billing-host.default_seller_ref' => $this->scope->sellerRef,
            'edufy-billing-host.environment' => 'test',
            'edufy-billing-host.execution.callback_seller' => $this->scope->sellerRef,
            'edufy-billing-host.execution.directory' => $this->directory,
            'edufy-billing-host.execution.callback_namespace' => $this->scope->intentOwnerNamespace,
            'edufy-billing-host.financial_session_authority.actor_ref' => 'worker']);
        $this->amount = Money::parse('122.00', 'RUB');
    }

    private function dossier(string $kind, array $identity, array $values = []): void
    {
        $digest = hash('sha256', EdufyMerchantCredentials::json($identity));
        $claims = ['kind' => $kind, 'identity' => $digest, 'expiresAt' => time() + 600] + $values;
        $sig = hash_hmac('sha256', EdufyMerchantCredentials::json($claims), str_repeat('authority', 32));
        file_put_contents($this->directory.'/'.$kind.'-'.$digest.'.json', json_encode(['claims' => $claims, 'signature' => $sig], JSON_THROW_ON_ERROR));
    }

    private function merchant(string $driver = 'yookassa'): array
    {
        $details = new CapabilityDetails('1', true, false, 'account', 86400, true, 'eventual', 86400,
            CaptureMode::None, false, true, true, true, true, true, true, false, false, false, false, true,
            'merchant-api:'.$this->scope->installationRef, 'original-reference', 'qualified');
        $cap = new CapabilitySnapshot('cap-'.$driver, $driver, $driver.'.v1', '1', 'account', [EffectKind::Charge, EffectKind::Refund],
            ['RUB'], ProviderEvidenceMode::CumulativeSnapshot, false, true, false, false, true, true, true, null,
            QualificationMode::ProviderVerified, 'qualified', 'sha256:'.hash('sha256', $driver), $details);
        $m = new MerchantRevision('revision', $this->scope, 'account', $driver, $driver, $driver.'.v1', $cap->snapshotRef, $cap->digest,
            new SecretRef('secret://billing/merchant'), 'version', ['RUB'], $cap->digest, new DateTimeImmutable('2020-01-01T00:00:00Z'),
            new MerchantRevisionPolicy(new DateTimeImmutable('2020-01-01T00:00:00Z'), null, null, 'v1', 'hook', 'proof', '40702810000000000001', 'mandate'));
        $secret = json_encode(['shopId' => 'shop', 'secretKey' => 'fixture', 'atolGroup' => 'group',
            'atolLogin' => 'login', 'atolPassword' => 'pass', 'sno' => 'osn', 'companyEmail' => 'shop@example.org',
            'paymentAddress' => 'example.org'], JSON_THROW_ON_ERROR);
        $name = 'P53_MERCHANT_CREDENTIAL';
        foreach (['EDUFY_WIRE_CREDENTIAL_NAMES' => $name, $name => $secret] as $key => $value) {
            $prior = getenv($key);
            putenv($key.'='.$value);
            $this->beforeApplicationDestroyed(static fn () => putenv($prior === false ? $key : $key.'='.$prior));
        }
        foreach (['new', 'lookup', 'refund', 'inventory'] as $purpose) {
            $this->dossier('credential', [$m->scope, $m->revisionRef, $m->merchantAccountRef, $m->credentialVersionRef, $m->credentialRef->locator, $purpose],
                ['continuityProofRef' => 'proof-'.$purpose]);
            $this->dossier('material', [$m->credentialRef->locator, 'account', 'version', $purpose, 'proof-'.$purpose],
                ['credentialName' => $name, 'credentialDigest' => hash('sha256', $secret)]);
        }
        foreach ($cap->supportedEffects as $kind) {
            $this->dossier('qualification', [$m, $cap, $kind]);
        }

        return [$m, $cap];
    }

    private function binding(CapabilitySnapshot $cap): FrozenBinding
    {
        return new FrozenBinding($this->scope, 'standalone-billium', 'intent', 'pay', 'revision', 'account',
            $cap->driverId, $cap->driverContractVersion, $cap->digest, 'semantic', '1', null, 'checkout');
    }

    public function test_container_resolves_all_host_bindings_and_rejects_production_fake(): void
    {
        $groups = config('edufy-billing-host.bindings');
        foreach ($groups as $group) {
            foreach ((array) $group as $class) {
                self::assertInstanceOf($class, app($class));
            }
        }
        foreach ([WriterAdmission::class, AdapterQualification::class, ExecutionOriginResolver::class, ExecutionReadiness::class] as $spi) {
            self::assertInstanceOf(EdufyExecutionReadiness::class, app($spi));
        }
        self::assertInstanceOf(EdufyMerchantCredentials::class, app(MerchantCredentials::class));
        self::assertInstanceOf(EdufyDispatchEgress::class, app(DispatchEgress::class));
        self::assertInstanceOf(YooKassaAbsenceVerifier::class, app(ProviderAbsenceVerifier::class));
        $drivers = app(PaymentDrivers::class);
        self::assertInstanceOf(YooKassaPaymentDriver::class, $drivers->resolve('yookassa', 'yookassa.v1'));
        self::assertInstanceOf(BankTransferPaymentDriver::class, $drivers->resolve('bank_transfer', 'bank_transfer.v1'));
        self::assertInstanceOf(AtolFiscalDriver::class, app(FiscalDrivers::class)->resolve('atol', 'atol.v5'));
        $this->app->detectEnvironment(fn () => 'production');
        $this->expectExceptionMessage('production_fake_forbidden');
        $drivers->resolve('fake', 'fake.v1');
    }

    public function test_s13_rejects_before_http_inside_sql_transaction(): void
    {
        Http::fake();
        try {
            DB::transaction(fn () => app(EdufyDispatchEgress::class)->request('GET', 'https://api.yookassa.ru/v3/payments'));
            self::fail('Expected Tx0 guard');
        } catch (LogicException $e) {
            self::assertStringContainsString('Tx0', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public static function blockedRefunds(): array
    {
        return [['blocked', true], ['maxRefundableMinor', 12199], ['dispute', true]];
    }

    #[DataProvider('blockedRefunds')]
    public function test_e2e14_blocks_psp_refund(string $field, mixed $value): void
    {
        Http::fake();
        [$m, $cap] = $this->merchant();
        $binding = $this->binding($cap);
        $req = new DriverRequest(new DispatchDecision('refund', 'attempt', 1, 1, 'ticket', 'fence', null, 'digest'), $binding, $cap,
            $this->amount, 'ref', app(MerchantCredentials::class)->resolve($m, 'refund'));
        $this->dossier('refund-freeze', [$binding, 'refund', 'ref', $this->amount->toWire()], [$field => $value] + [
            'state' => 'frozen_pending_submit', 'freezeToken' => 'freeze', 'blocked' => false, 'dispute' => false, 'maxRefundableMinor' => 12200]);
        try {
            app(YooKassaPaymentDriver::class)->refund($req);
            self::fail('Expected pre-PSP refusal');
        } catch (ProblemException $e) {
            self::assertStringContainsString('Refund blocked', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_only_closed_authenticated_inventory_can_issue_the_certificate(): void
    {
        [$merchant, $cap] = $this->merchant();
        $binding = $this->binding($cap);
        $from = new DateTimeImmutable('2026-01-01T00:00:00.100000Z');
        $through = $from->modify('+2 hours');
        $store = $this->createStub(ExecutionStore::class);
        $store->method('operation')->willReturn(new OperationRecord(1, 'pay', 'pay', EffectKind::Charge, $binding, $this->amount, 0, 'unknown', 'digest', null, $from));
        $store->method('attemptForOperation')->willReturn(new AttemptRecord(1, 'attempt', 'pay', 'reference', AttemptState::Unknown, 1, null, null,
            1, 'owner', null, 'digest', $from->modify('+1 minute'), $through->modify('-1 minute'), null));
        $this->app->instance(ExecutionStore::class, $store);
        $registry = $this->createStub(MerchantRegistry::class);
        $registry->method('capabilities')->willReturn($cap);
        $this->app->instance(MerchantRegistry::class, $registry);
        $this->dossier('closed-dispatch', [$binding, 'pay', 'reference', $cap->details->lookupNamespace, 'qualified'], [
            'effectKind' => 'charge', 'retired' => true, 'egressClosed' => true, 'certificateRef' => 'absent',
            'coverageFrom' => $from->format('Y-m-d\TH:i:s.uP'), 'coverageThrough' => $through->format('Y-m-d\TH:i:s.uP'),
            'closedDispatchManifestDigest' => 'sha256:'.str_repeat('a', 64), 'retirementProofDigest' => 'sha256:'.str_repeat('b', 64), 'egressFenceRef' => 'fence']);
        $pages = [[['payments', null], [], ['payments', 'next']], [['payments', 'next'], [], ['refunds', null]], [['refunds', null], [], null]];
        $this->dossier('inventory', [$merchant, $from], ['providerNamespace' => $cap->details->lookupNamespace, 'watermark' => 'closed:317',
            'coverageThrough' => $through->format('Y-m-d\TH:i:s.uP'), 'inventoryDigest' => 'sha256:'.hash('sha256', '[]'),
            'pageDigests' => array_map(static fn ($page) => hash('sha256', EdufyMerchantCredentials::json($page)), $pages)]);
        Http::fakeSequence()->push(['type' => 'list', 'items' => [], 'next_cursor' => 'next'])->push([], 503)
            ->push(['type' => 'list', 'items' => [], 'next_cursor' => 'next'])->push(['type' => 'list', 'items' => []])->push(['type' => 'list', 'items' => []]);
        $driver = app(YooKassaPaymentDriver::class);
        $request = new LookupRequest($binding, 'pay', 'reference', null, app(MerchantCredentials::class)->resolve($merchant, 'lookup'));
        $collector = app(YooKassaAbsenceEvidenceCollector::class);
        self::assertNull($collector->recover($driver, $request, $merchant, $cap)->absence);
        $cert = $collector->recover($driver, $request, $merchant, $cap)->absence;
        self::assertNotNull($cert);
        $verify = app(ProviderAbsenceVerifier::class);
        $verify->verify($cert, $binding);
        $fields = get_object_vars($cert);
        // Same-second changes, including expiry, are signed at UTC microsecond precision.
        $fields['expiresAt'] = new DateTimeImmutable('+1 day');
        $fields['expiresAt'] = new DateTimeImmutable($fields['expiresAt']->format('Y-m-d H:i:s').'.100000', $fields['expiresAt']->getTimezone());
        $fields['providerReference'] = 'original|merchant';
        $fields['providerNamespace'] = 'api';
        $fields['signatureDigest'] = 'hmac-sha256:'.hash_hmac('sha256', YooKassaAbsenceVerifier::canonicalSigningPayload(new AbsenceCertificate(...$fields), $binding), str_repeat('absence', 32));
        $verify->verify(new AbsenceCertificate(...$fields), $binding);
        $otherScope = new ExecutionScope('different-installation', $this->scope->sellerRef, 'test', $this->scope->intentOwnerNamespace);
        $mutations = [['scope', $otherScope], ['merchantRevisionRef', 'other'], ['merchantAccountRef', 'other']];
        $invalid = [['signatureDigest' => 'hmac-sha256:bad'], ['expiresAt' => $from], ['providerCompletenessWatermark' => ' '],
            ['issuerRef' => 'other'], ['closedDispatchManifestDigest' => 'invalid'],
            ['providerReference' => 'original', 'providerNamespace' => 'merchant|api']];
        foreach ($mutations as [$key,$value]) {
            $invalid[] = ['binding' => new FrozenBinding(...array_replace(get_object_vars($binding), [$key => $value]))];
        }
        foreach (['coverageFrom', 'coverageThrough', 'expiresAt'] as $key) {
            $invalid[] = [$key => $fields[$key]->modify('+800000 microseconds')];
        }
        $expired = array_replace($fields, ['expiresAt' => $from]);
        $expired['signatureDigest'] = 'hmac-sha256:'.hash_hmac('sha256',
            YooKassaAbsenceVerifier::canonicalSigningPayload(new AbsenceCertificate(...$expired), $binding), str_repeat('absence', 32));
        $invalid[] = $expired;
        try {
            $verify->verify(new AbsenceCertificate(...$fields), new FrozenBinding(...array_replace(get_object_vars($binding), ['merchantRevisionRef' => 'different'])));
            self::fail('Accepted a certificate for a different requested binding');
        } catch (ProblemException $e) {
            self::assertStringContainsString('Invalid YooKassa absence', $e->getMessage());
        }
        foreach ($invalid as $change) {
            $bad = new AbsenceCertificate(...array_replace($fields, $change));
            try {
                $verify->verify($bad, $bad->binding);
                self::fail('Accepted certificate mutation '.array_key_first($change));
            } catch (ProblemException $e) {
                self::assertStringContainsString('Invalid YooKassa absence', $e->getMessage());
            }
        }
    }

    /** Start the real execution, fiscal and ledger modules on the run-owned commerce schema. */
    private function admit(string $driver, string $method, string $cashRegister = 'yookassa'): array
    {
        BilliumPgFixture::install();
        $scope = $this->scope;
        $profile = 'standalone-billium';
        config(['billium.execution.outgoing_enabled' => true]);
        $this->app->instance(BilliumOptions::class, BilliumOptions::fromArray(config('billium')));
        $caller = new Caller($scope->sellerRef, 'test', $scope->installationRef, 'worker', [$profile], [$scope->intentOwnerNamespace], ['commerce.payments.reconcile']);
        $context = new readonly class($caller) implements CallerContext
        {
            public function __construct(private Caller $caller) {}

            public function current(): Caller
            {
                return $this->caller;
            }

            public function relayCaller(): Caller
            {
                return $this->caller;
            }
        };
        $this->app->instance(CallerContext::class, $context);
        $support = InstalledVersions::getInstallPath('axiomasoft/billium-core').'/tests/Support';
        require_once $support.'/FixedSessionAdmission.php';
        require_once $support.'/SimulatedFinancialAuthorityEvidence.php';
        $tokens = new FixedSessionAdmission;
        $this->app->instance(FinancialSessionAdmission::class, $tokens);
        SimulatedFinancialAuthorityEvidence::reset();
        $authority = SimulatedFinancialAuthorityEvidence::install($this->app);
        $installation = app(Installation::class);
        $installation->init($scope->installationRef);
        $open = ['owner-1', 1, 1, 1, 'evidence:open'];
        $authority->issueTransition('open', 'open', $open);
        $installation->openSession('open', ...$open);
        $activate = [1, 'certificate:p53', 'admission:p53', 'evidence:activate'];
        $authority->issueTransition('activate', 'activate', $activate);
        $installation->activateSession('activate', ...$activate);
        $tokens->set(FixedSessionAdmission::token($scope->installationRef, expiresIn: '+5 minutes'));
        SimulatedFinancialAuthorityEvidence::admitCurrent($this->app);

        $modules = app(ModuleRegistry::class);
        $registrar = new DatabaseEventContractRegistrar(DB::connection('commerce_maintenance'), $modules);
        foreach (['execution', 'ledger'] as $module) {
            $registrar->register($registrar->plan($modules->descriptor($module), true));
        }
        [$merchant, $cap] = $this->merchant($driver);
        $selection = new FinancialScope($scope->installationRef, $scope->sellerRef, 'test', $scope->intentOwnerNamespace, $profile);
        $store = app(ExecutionStore::class);
        $runner = app(OperationRunner::class);
        $runner->run(new OperationSpec('execution.merchant_fixture', $scope->sellerRef, 'test', FinancialMode::Administrative,
            ModuleOperationClass::HistoricalRead, ['execution', 'platform'], financialScope: $selection),
            function (TransactionContext $ctx) use ($merchant, $cap, $store, $scope) {
                $store->appendMerchantRevision($ctx, $merchant, $cap);
                $registry = app(DatabaseMerchantRegistry::class);
                foreach (['new', 'lookup', 'refund'] as $purpose) {
                    $registry->appendLifecycle($ctx, $scope, 'revision', 'enable-'.$purpose, $purpose === 'new' ? 'enable_new' : 'enable_recovery',
                        $purpose, new DateTimeImmutable('-1 day'), $purpose === 'new' ? null : new DateTimeImmutable('+1 day'), 'approved', 'approval-'.$purpose);
                    $registry->appendCredential($ctx, $merchant, 'credential-'.$purpose, 'version', $merchant->credentialRef, $purpose,
                        new DateTimeImmutable('-1 day'), new DateTimeImmutable('+1 day'), 'proof-'.$purpose, null);
                }

                return new PlatformReceipt('execution.fixture', ['ready' => true]);
            })->orThrow();
        $runner->run(new OperationSpec('execution.namespace_fixture', $scope->sellerRef, 'test', FinancialMode::Active,
            ModuleOperationClass::NewIntent, ['execution', 'platform'], financialScope: $selection), function (TransactionContext $ctx) use ($scope, $store) {
                $store->transitionNamespace($ctx, $scope, NamespaceState::Open, 0, 'complete-history');

                return new PlatformReceipt('execution.fixture', ['ready' => true]);
            })->orThrow();
        $account = new BillingAccountScope($scope->sellerRef, 'test', 'account');
        $ledger = app(Ledger::class);
        $ledger->recordObligation(new RecordObligation('record', $account, 'debt', 'basis', 'buyer', 'component', $this->amount, 'sha256:'.str_repeat('a', 64)))->orThrow();
        $ledger->createInvoice(new CreateInvoice('draft', $account, 'invoice', 'buyer', [new InvoiceLineInput('debt', 2200)]))->orThrow();
        $ledger->issueInvoice(new IssueInvoice('issue', $account, 'invoice'))->orThrow();
        $ledger->declareSettlementIntent(new DeclareSettlementIntent('declare', $account, 'intent', 'RUB', ['debt']))->orThrow();
        $wire = (new Codec)->decode(json_encode(['schema' => 'payment.execute.v1', 'commandKey' => (string) Str::uuid(),
            'installationRef' => $scope->installationRef, 'sellerRef' => $scope->sellerRef, 'environment' => 'test', 'operationRef' => 'pay', 'operationKind' => 'charge',
            'source' => ['context' => 'checkout', 'intentRef' => 'intent', 'orderRef' => 'order'], 'executionProfile' => $profile, 'routingEpoch' => 1,
            'merchantAccountRef' => 'account', 'money' => $this->amount->toWire(), 'bindingRevision' => 'revision', 'requestedAt' => '2026-11-17T00:00:00Z'], JSON_THROW_ON_ERROR));
        $origin = new OriginDecision($scope, 'pay', 'intent', 'checkout', $profile, 1, null, 'sha256:'.str_repeat('b', 64), 'policy', null);
        $this->dossier('origin', [$scope, 'pay', 'intent'], get_object_vars($origin));
        $binding = new FrozenBinding($scope, $profile, 'intent', 'pay', 'revision', 'account', $driver, $driver.'.v1', $cap->digest,
            PaymentIdentity::semantic($scope, $wire, $merchant, $origin), PaymentIdentity::VERSION, null, 'checkout', $origin, 'order');
        $release = config('billium.execution.release_evidence_ref');
        $retention = config('billium.execution.retention_policy_ref');
        $this->dossier('release', [$scope->installationRef, 'test', $release, $retention]);
        $this->dossier('readiness', [$release, $retention, $binding, EffectKind::Charge, 'RUB']);
        $this->dossier('payment', [$binding, 'pay'], ['segment' => $driver === 'bank_transfer' ? 'b2g' : 'b2c', 'method' => $method,
            'returnUrl' => 'https://example.org/return', 'cashRegister' => $cashRegister, 'operation_key' => 'p53-payment', 'legalDocumentRef' => 'legal']);
        $documents = $this->createStub(LegalDocumentQueries::class);
        $documents->method('find')->willReturn(new LegalDocumentView(1, 'legal', $scope->sellerRef, 'test', DocumentType::Invoice, 'invoice', 1,
            'series', '2026', 1, 'СЧ-Г-2026-001', LegalDocumentStatus::Issued, 1, 1, 1, 'basis', 'approved', 'RUB', 10000, 2200, 12200,
            ['taxId' => '7701234567'], ['email' => 'buyer@example.org', 'taxId' => '7707654321'],
            ['lines' => [['lineRef' => 'line', 'taxCode' => 'RU_VAT_22', 'grossMinor' => 12200]]], [],
            [['lineRef' => 'line', 'quantity' => '1', 'description' => 'Курс', 'componentRef' => 'edu.course']], [], null, null, null, 'issued', '2026-01-01'));
        $this->app->instance(LegalDocumentQueries::class, $documents);
        $admitted = app(RootPaymentCommands::class)->admit($scope, $wire)->orThrow();
        $attempt = $store->attempt($scope, $admitted->body['evidenceRefs'][0]);
        $request = new DispatchRequest($scope, 'pay', $attempt->attemptRef, $attempt->providerReference, EffectKind::Charge, $this->amount,
            AuthorityClaims::bindingDigest($binding), $cap->digest, 'owner-1', 1, 1, 1, 1, $attempt->leaseFence + 1, 'billium.psp_dispatch.v1');
        $this->dossier('writer', [$request], ['issuerRef' => 'authority', 'egressFenceRef' => 'fence']);

        return [$binding, $attempt, $merchant, $cap];
    }

    private function assertInvoiceSettledOnce(): void
    {
        $destination = 'ledger.inbox.payment_observation';
        $scope = new FinancialScope($this->scope->installationRef, $this->scope->sellerRef, 'test',
            $this->scope->intentOwnerNamespace, 'standalone-billium');
        $rows = DB::connection('commerce_maintenance')->table('commerce.billium_outbox_command')
            ->whereRaw("source_scope::jsonb->>'installationRef' = ?", [$scope->installationRef])
            ->where('business_ref', 'pay')->orderBy('id')->get();
        self::assertNotEmpty($rows);
        $messages = [];
        foreach ($rows as $row) {
            $message = ['schema' => $row->command_schema, 'commandRef' => $row->command_ref,
                'businessRef' => $row->business_ref, 'commandType' => $row->command_type,
                'payloadDigest' => $row->payload_digest, 'payload' => json_decode($row->payload, flags: JSON_THROW_ON_ERROR)];
            $digest = FactualCommandBinding::digest($destination, $message, $scope);
            $this->dossier('observation', [$destination, $scope, $message['commandRef'], $digest]);
            $messages[] = $message;
        }
        $report = app(CommandOutboxRelay::class)->relay();
        self::assertSame(0, $report->failed);
        self::assertSame(count($messages), $report->delivered);
        foreach ($messages as $message) {
            app(BillingObservationTransport::class)->publishQualified($destination, $message, $scope);
        }
        $queries = app(LedgerQueries::class);
        self::assertSame('0.00', $queries->obligation('debt')['open']['amount']);
        self::assertSame('0.00', $queries->invoice('invoice')['open']['amount']);
        self::assertSame('122.00', $queries->invoice('invoice')['allocated']['amount']);
        self::assertSame(1, DB::connection('commerce_maintenance')->table('commerce.billium_allocation')
            ->where('installation_ref', $this->scope->installationRef)->count());
    }

    public function test_e2e13_timeout_and_404_then_repeated_webhook_settles_once(): void
    {
        [$binding,$attempt,$merchant,$cap] = $this->admit('yookassa', 'card');
        $policy = app(EdufyFiscalPolicySelector::class);
        $fiscal = app(FiscalOrchestrator::class);
        $policy->configure($fiscal, $this->scope, 'standalone-billium', FiscalOperationKind::Charge, 'b2c', 'card');
        $meta = ['operation' => 'pay', 'reference' => $attempt->providerReference, 'revision' => 'revision', 'binding' => AuthorityClaims::bindingDigest($binding), 'kind' => 'charge'];
        $object = ['id' => 'yk-id', 'metadata' => $meta, 'status' => 'succeeded', 'test' => true, 'recipient' => ['account_id' => 'shop'],
            'amount' => ['value' => '122.00', 'currency' => 'RUB']];
        $capacity = DB::connection('commerce_maintenance')->table('commerce.billium_execution_capacity')
            ->where('installation_ref', $this->scope->installationRef)->where('root_operation_ref', 'pay');
        $admittedCapacity = $capacity->first();
        self::assertNotNull($admittedCapacity);
        $status = 'missing';
        Http::fake(function ($request) use (&$status, $object) {
            if ($request->method() === 'POST') {
                self::assertSame(11, $request['receipt']['items'][0]['vat_code']);
                self::assertSame('bank_card', $request['payment_method_data']['type']);
                self::assertSame(['p53-payment'], $request->header('Idempotence-Key'));
                throw new ConnectionException('accepted then disconnected');
            }
            if (str_contains($request->url(), '/receipts')) {
                return Http::response(['items' => [['id' => 'receipt', 'type' => 'payment', 'payment_id' => 'yk-id', 'status' => 'succeeded', 'fiscal_document_number' => '321']]]);
            }

            return $status === 'missing' ? Http::response([], 404) : Http::response(['status' => $status] + $object);
        });
        $worker = app(AttemptWorker::class);
        $dispatch = $worker->dispatch($this->scope, $attempt->attemptRef, 'sender', new DateTimeImmutable('+1 minute'))->orThrow();
        self::assertSame('unknown', $dispatch->body['status']);
        $lookup = new LookupRequest($binding, 'pay', $attempt->providerReference, 'yk-id', app(MerchantCredentials::class)->resolve($merchant, 'lookup'));
        $driver = app(YooKassaPaymentDriver::class);
        $missing = $driver->lookup($lookup);
        self::assertSame(ProviderLookupState::Unavailable, $missing->state);
        self::assertNull($missing->absence);
        self::assertSame(AttemptState::Unknown, app(ExecutionStore::class)->attempt($this->scope, $attempt->attemptRef)->state);
        self::assertSame('122.00', app(LedgerQueries::class)->obligation('debt')['open']['amount']);
        self::assertEquals($admittedCapacity, $capacity->first());
        $status = 'canceled';
        $canceled = $driver->lookup($lookup);
        self::assertSame('declined', $driver->normalize($canceled->evidence, $cap)->normalizedStatus);
        self::assertNull($canceled->absence);
        $status = 'succeeded';
        Storage::fake('local');
        $raw = json_encode(['type' => 'notification', 'event' => 'payment.succeeded', 'object' => $object], JSON_THROW_ON_ERROR);
        foreach ([false, true] as $duplicate) {
            $request = Request::create('/billing/webhooks/yookassa', 'POST', server: ['REMOTE_ADDR' => '185.71.76.1', 'CONTENT_TYPE' => 'application/json'], content: $raw);
            $response = app(PaymentWebhookController::class)($request, 'yookassa');
            self::assertSame(200, $response->getStatusCode());
            self::assertSame($duplicate, $response->getData(true)['duplicate']);
        }
        self::assertSame(AttemptState::Succeeded, app(ExecutionStore::class)->attempt($this->scope, $attempt->attemptRef)->state);
        $this->assertInvoiceSettledOnce();
        $intents = $fiscal->intentsForRoot($this->scope, 'pay');
        self::assertCount(1, $intents);
        self::assertSame(FiscalReceiptKind::Sale, $intents[0]->receiptKind);
        self::assertSame(FiscalIntentState::Registered, $fiscal->dispatchIntent($this->scope, $intents[0]->intentRef)->state);
    }

    public function test_b2g_statement_import_reconciles_the_invoice(): void
    {
        [$binding,$attempt,$merchant] = $this->admit('bank_transfer', 'bank_transfer');
        Http::fake();
        $fiscal = app(FiscalOrchestrator::class);
        $policy = app(EdufyFiscalPolicySelector::class)->configure($fiscal, $this->scope, 'standalone-billium',
            FiscalOperationKind::Charge, 'b2g', 'bank_transfer');
        self::assertSame(FiscalRoute::None, $policy->fiscalRoute);
        $worker = app(AttemptWorker::class);
        $driver = app(BankTransferPaymentDriver::class);
        self::assertSame('pending', $worker->dispatch($this->scope, $attempt->attemptRef, 'sender', new DateTimeImmutable('+1 minute'))->orThrow()->body['status']);
        $statement = "1CClientBankExchange\r\nСекцияДокумент=Платежное поручение\r\nНомер=41\r\nДата=20.11.2026\r\nДатаПоступило=20.11.2026\r\n".
            "Сумма=122.00\r\nПолучательСчет=40702810000000000001\r\nПлательщикИНН=7707654321\r\nНазначениеПлатежа=Оплата по СЧ-Г-2026-001\r\nКонецДокумента\r\nКонецФайла\r\n";
        $this->dossier('bank-statement', [$this->scope, 'account', 'СЧ-Г-2026-001'], ['documentId' => '20.11.2026/41',
            'contentBase64' => base64_encode(mb_convert_encoding($statement, 'Windows-1251', 'UTF-8'))]);
        $lookup = new LookupRequest($binding, 'pay', $attempt->providerReference, null, app(MerchantCredentials::class)->resolve($merchant, 'lookup'));
        $first = $driver->lookup($lookup);
        $second = $driver->lookup($lookup);
        self::assertSame($first->evidence->evidenceRef, $second->evidence->evidenceRef);
        // The pending bank attempt is scheduled for a lookup one second after dispatch.
        usleep(1_100_000);
        foreach ([1, 2] as $delivery) {
            $this->artisan('commerce.payments.reconcile', ['seller' => $this->scope->sellerRef,
                'namespace' => $this->scope->intentOwnerNamespace, 'operation' => 'pay'])->assertExitCode(0);
        }
        $this->assertInvoiceSettledOnce();
        self::assertSame([], $fiscal->syncActualEffectsForRoot($this->scope, 'pay', 'standalone-billium'));
        Http::assertNothingSent();
    }

    public function test_sbp_sale_and_unknown_refund_keep_independent_atol_receipts(): void
    {
        [$binding,$attempt,$merchant,$cap] = $this->admit('yookassa', 'sbp', 'atol');
        $fiscal = app(FiscalOrchestrator::class);
        foreach ([FiscalOperationKind::Charge, FiscalOperationKind::Refund, FiscalOperationKind::Correction] as $kind) {
            app(EdufyFiscalPolicySelector::class)->configure($fiscal, $this->scope, 'standalone-billium', $kind, 'b2c', 'sbp', 'atol');
        }
        $payment = $refund = $receipts = [];
        Http::fake(function ($request) use (&$payment, &$refund, &$receipts) {
            EdufyDispatchEgress::assertTx0();
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v3/payments') {
                self::assertSame('sbp', $request['payment_method_data']['type']);
                self::assertArrayNotHasKey('receipt', $request->data());
                $payment = ['id' => 'payment-id', 'test' => true, 'recipient' => ['account_id' => 'shop'], 'status' => 'succeeded',
                    'amount' => $request['amount'], 'metadata' => $request['metadata']];

                return Http::response($payment);
            }
            if ($path === '/v3/refunds') {
                self::assertSame('payment-id', $request['payment_id']);
                $refund = ['id' => 'refund-id', 'payment_id' => 'payment-id', 'status' => 'succeeded', 'amount' => $request['amount'], 'metadata' => $request['metadata']];
                $payment['refunded_amount'] = $refund['amount'];
                throw new ConnectionException('refund accepted, reply lost');
            }
            if ($path === '/v3/payments/payment-id') {
                return Http::response($payment);
            }
            if ($path === '/v3/refunds/refund-id') {
                return Http::response($refund);
            }
            if (str_ends_with($path, '/getToken')) {
                return Http::response(['token' => 'fixture-token']);
            }
            if (str_contains($path, '/report/')) {
                $external = $receipts[basename($path)];

                return Http::response(['external_id' => $external, 'uuid' => basename($path), 'status' => 'done', 'payload' => ['fiscal_document_number' => 55]]);
            }
            $action = basename($path);
            self::assertContains($action, ['sell', 'sell_refund', 'sell_correction', 'sell_refund_correction']);
            self::assertStringContainsString('"total":122.00', $request->body());
            self::assertStringContainsString('"type":"vat22"', $request->body());
            self::assertSame(['fixture-token'], $request->header('Token'));
            $receipts[$action] = $request['external_id'];

            return Http::response(['uuid' => $action, 'status' => 'wait']);
        });
        $worker = app(AttemptWorker::class);
        $charge = $worker->dispatch($this->scope, $attempt->attemptRef, 'sender', new DateTimeImmutable('+1 minute'))->orThrow();
        $db = DB::connection('commerce_maintenance');
        $transport = $db->table('commerce.billium_execution_provider_evidence')->where('evidence_ref', $charge->body['evidenceRefs'][0])->value('sanitized_payload');
        app(EvidenceReducer::class)->reduce(json_decode($transport, true, flags: JSON_THROW_ON_ERROR)['retainedProviderWorkRef']);
        $this->assertInvoiceSettledOnce();
        $wire = (new Codec)->decode(json_encode(['schema' => 'payment.refund.v1', 'commandKey' => (string) Str::uuid(),
            'installationRef' => $this->scope->installationRef, 'sellerRef' => $this->scope->sellerRef, 'environment' => 'test',
            'operationRef' => 'return', 'originalOperationRef' => 'pay', 'source' => ['context' => 'checkout', 'intentRef' => 'refund-intent', 'orderRef' => 'order'],
            'money' => $this->amount->toWire(), 'reasonCode' => 'returned_goods', 'category' => 'customer_return', 'requestedAt' => '2026-11-20T12:00:00Z'], JSON_THROW_ON_ERROR));
        $this->dossier('readiness', [config('billium.execution.release_evidence_ref'), config('billium.execution.retention_policy_ref'), $binding, EffectKind::Refund, 'RUB']);
        $admission = app(RefundCommands::class)->admit($this->scope, $wire)->orThrow();
        $child = app(ExecutionStore::class)->attempt($this->scope, $admission->body['evidenceRefs'][0]);
        $claims = new DispatchRequest($this->scope, 'return', $child->attemptRef, $child->providerReference, EffectKind::Refund, $this->amount,
            AuthorityClaims::bindingDigest($binding), $cap->digest, 'owner-1', 1, 1, 1, 1, $child->leaseFence + 1, 'billium.psp_dispatch.v1');
        $this->dossier('writer', [$claims], ['issuerRef' => 'authority', 'egressFenceRef' => 'refund-fence']);
        $this->dossier('refund-freeze', [$binding, 'return', $child->providerReference, $this->amount->toWire()], ['state' => 'frozen_pending_submit',
            'freezeToken' => 'reserved-credits', 'blocked' => false, 'dispute' => false, 'maxRefundableMinor' => 12200]);
        $this->dossier('payment', [$binding, 'return'], ['segment' => 'b2c', 'method' => 'sbp', 'cashRegister' => 'atol', 'legalDocumentRef' => 'legal', 'operation_key' => 'p53-refund']);
        self::assertSame('unknown', $worker->dispatch($this->scope, $child->attemptRef, 'sender', new DateTimeImmutable('+1 minute'))->orThrow()->body['status']);
        $reservation = $db->table('commerce.billium_execution_reservation')->where('installation_ref', $this->scope->installationRef)->where('operation_ref', 'return');
        self::assertSame('held', $reservation->value('state'));
        $raw = json_encode(['type' => 'notification', 'event' => 'refund.succeeded', 'object' => $refund], JSON_THROW_ON_ERROR);
        $callback = Request::create('/billing/webhooks/yookassa', 'POST', server: ['REMOTE_ADDR' => '185.71.76.1'], content: $raw);
        self::assertSame(200, app(PaymentWebhookController::class)($callback, 'yookassa')->getStatusCode());
        self::assertSame('consumed', $reservation->value('state'));
        $intents = $fiscal->intentsForRoot($this->scope, 'pay');
        self::assertEqualsCanonicalizing([FiscalReceiptKind::Sale, FiscalReceiptKind::Refund], array_column($intents, 'receiptKind'));
        foreach ($intents as $intent) {
            $submitted = $fiscal->dispatchIntent($this->scope, $intent->intentRef);
            self::assertSame(FiscalIntentState::Submitted, $submitted->state);
            self::assertSame(FiscalIntentState::Registered, $fiscal->lookupIntent($this->scope, $intent->intentRef)->state);
            $correction = $fiscal->createCorrection(new FiscalCorrectionRequest($this->scope, $intent->intentRef,
                $this->amount, 'correction', 'basis-'.$intent->intentRef, ['legalDocumentRef' => 'legal',
                    'correction_info' => ['type' => 'self', 'base_date' => '20.11.2026', 'base_number' => '41']]));
            $corrected = $fiscal->dispatchIntent($this->scope, $correction->intentRef);
            self::assertSame(FiscalIntentState::Submitted, $corrected->state);
            $raw = json_encode(['external_id' => $corrected->externalId, 'uuid' => $corrected->providerReceiptId,
                'status' => 'done', 'payload' => ['fiscal_document_number' => 58]], JSON_THROW_ON_ERROR);
            foreach (['invalid', hash_hmac('sha256', $raw, str_repeat('atol-callback', 32))] as $sig) {
                $callback = Request::create('/billing/webhooks/atol', 'POST', server: ['HTTP_X_ATOL_SIGNATURE' => $sig], content: $raw);
                $response = app(PaymentWebhookController::class)($callback, 'atol');
                self::assertSame($sig === 'invalid' ? 403 : 200, $response->getStatusCode());
            }
        }
        self::assertEqualsCanonicalizing(['sell', 'sell_refund', 'sell_correction', 'sell_refund_correction'], array_keys($receipts));
    }
}
