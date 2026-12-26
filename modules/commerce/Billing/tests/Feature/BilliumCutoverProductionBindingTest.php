<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Contracts\CreditAccountAuthorityPort;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Database\Seeders\BilliumUsageAndRatingSeeder;
use Billing\Infrastructure\Billium\Cutover\BilliumQualifiedMoneyAdapter;
use Billing\Infrastructure\Billium\Cutover\CreditUnitCapabilityCheck;
use Billing\Infrastructure\Billium\Cutover\UnsupportedMonetaryCurrencyException;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billium\Collection\Contracts\CollectionConsentGuard;
use Billium\Contracts\Data\Currency;
use Billium\Contracts\Data\Money;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Contracts\Runtime\EventPublisher;
use Billium\Core\Contracts\Runtime\FinancialAuthorityEvidence;
use Billium\Core\Contracts\Runtime\FinancialSessionAdmission;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Tests\Support\FixedSessionAdmission;
use Billium\Core\Tests\Support\ObservationFactory;
use Billium\Core\Tests\Support\SimulatedFinancialAuthorityEvidence;
use Billium\Documents\Contracts\DocumentRenderer;
use Billium\Documents\Contracts\DocumentStorage;
use Billium\Documents\Contracts\DocumentTaxSnapshotPort;
use Billium\Execution\Contracts\Fiscal\FiscalDrivers;
use Billium\Execution\Contracts\PaymentDrivers;
use Billium\Execution\Contracts\ProviderAbsenceVerifier;
use Billium\Ledger\Contracts\Ledger;
use Billium\Ledger\Contracts\ObservationApplier;
use Billium\Ledger\Data\Obligations\RecordObligation;
use Billium\Ledger\Data\Runtime\BillingAccountScope;
use Billium\Ledger\Data\Settlements\DeclareSettlementIntent;
use Billium\Platform\Contracts\Installation\Installation;
use Billium\Rating\Contracts\PriceVersionStore;
use Billium\Rating\Contracts\TaxSnapshotPort;
use Billium\Usage\Contracts\UsageAttribution;
use Composer\InstalledVersions;
use Edufy\Testing\OwnerRuntimeFixture;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

require_once __DIR__.'/BilliumSchemaGrantsAndRlsTest.php';

trait BilliumCommerceScenario
{
    private Caller $caller;

    private string $directory;

    private string $fixtureOwner;

    private function startFinancialSession(string $seller, bool $schemaInstalled = false): void
    {
        BilliumPgFixture::install($schemaInstalled);
        $this->fixtureOwner = 'pgsql';
        $exit = Artisan::call('billium:event-contracts:register', ['--database' => 'commerce_maintenance']);
        self::assertSame(0, $exit, Artisan::output());
        DB::setDefaultConnection('commerce');
        $this->directory = sys_get_temp_dir().'/p54-'.Str::uuid();
        mkdir($this->directory, 0700);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->directory));
        foreach (['authority', 'dispatch', 'evidence', 'atol-callback'] as $key) {
            file_put_contents($this->directory.'/billing.'.$key.'.key', bin2hex(random_bytes(32)));
        }
        config(['billium.installation_ref' => 'p54-'.Str::uuid(), 'billium.execution.outgoing_enabled' => true,
            'edufy-billing-host.execution.directory' => $this->directory,
            'edufy-billing-host.rating' => ['credit_block_rub' => '10000.00', 'seat_rub' => '100', 'discounted_seat_rub' => '80', 'base_rub' => '1000']]);
        $this->caller = new Caller($seller, 'test', config('billium.installation_ref'), (string) Str::uuid(),
            ['embedded-commerz', 'tariffler']);
        $this->app->instance(CallerContext::class, new readonly class($this->caller) implements CallerContext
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
        });
        $support = InstalledVersions::getInstallPath('axiomasoft/billium-core').'/tests/Support/';
        foreach (['FixedSessionAdmission', 'SimulatedFinancialAuthorityEvidence', 'ObservationFactory'] as $fixture) {
            require_once $support.$fixture.'.php';
        }
        $tokens = new FixedSessionAdmission;
        $this->app->instance(FinancialSessionAdmission::class, $tokens);
        SimulatedFinancialAuthorityEvidence::reset();
        $issuer = SimulatedFinancialAuthorityEvidence::install($this->app);
        $installation = app(Installation::class);
        $installation->init($this->caller->installationRef);
        $open = ['owner-1', 1, 1, 1, 'evidence:open'];
        $issuer->issueTransition('open', 'p54-open', $open);
        $installation->openSession('p54-open', ...$open);
        $activate = [1, 'certificate:p54', 'admission:p54', 'evidence:activate'];
        $issuer->issueTransition('activate', 'p54-activate', $activate);
        $installation->activateSession('p54-activate', ...$activate);
        $tokens->set(FixedSessionAdmission::token($this->caller->installationRef, expiresIn: '+120 seconds'));
        SimulatedFinancialAuthorityEvidence::admitCurrent($this->app);
    }

    private function canonicalActor(): string
    {
        $id = (string) Str::uuid();
        OwnerRuntimeFixture::seedIdentityUser(DB::connection($this->fixtureOwner), $id, 'P54 test actor', $id.'@example.test');

        return $id;
    }

    private function signedClaims(string $kind, array $identity, array $values = []): string
    {
        $digest = hash('sha256', EdufyMerchantCredentials::json($identity));
        $claims = ['kind' => $kind, 'identity' => $digest, 'expiresAt' => time() + 300] + $values;
        $signature = hash_hmac('sha256', EdufyMerchantCredentials::json($claims), file_get_contents($this->directory.'/billing.authority.key'));
        $file = $this->directory.'/'.$kind.'-'.$digest.'.json';
        file_put_contents($file, json_encode(compact('claims', 'signature'), JSON_THROW_ON_ERROR));

        return $file;
    }

    private function recordSettledCharge(string $account, string $intent, string $operation, int $amount): string
    {
        $ledger = app(Ledger::class);
        $scope = new BillingAccountScope($this->caller->sellerRef, 'test', $account);
        $debt = 'debt-'.$operation;
        $ledger->recordObligation(new RecordObligation('record-'.$debt, $scope, $debt, 'basis-'.$debt,
            $account, 'listing', new Money($amount, Currency::of('RUB')), 'sha256:'.hash('sha256', $debt)))->orThrow();
        $ledger->declareSettlementIntent(new DeclareSettlementIntent('declare-'.$intent, $scope, $intent, 'RUB', [$debt]))->orThrow();
        $observation = ObservationFactory::charge($operation, 1, $amount, fields: [
            'businessIntentRef' => $intent, 'sellerRef' => $this->caller->sellerRef, 'installationRef' => $this->caller->installationRef,
            'partitionRef' => $operation,
        ]);
        app(ObservationApplier::class)->apply(ObservationFactory::json($observation));

        return $observation->evidenceRef;
    }
}

final class BilliumCutoverProductionBindingTest extends TestCase
{
    use BilliumCommerceScenario;

    public function test_commerce_production_bindings_and_monetary_currency_boundary(): void
    {
        $bindings = config('edufy-billing-host.bindings');
        foreach ([
            'caller_context' => CallerContext::class, 'financial_session_admission' => FinancialSessionAdmission::class,
            'financial_session_authority_client' => $bindings['financial_session_authority_client'],
            'financial_authority_evidence' => FinancialAuthorityEvidence::class,
            'event_publisher' => EventPublisher::class,
            'rating_tax_snapshot' => TaxSnapshotPort::class,
            'document_tax_snapshot' => DocumentTaxSnapshotPort::class,
            'document_storage' => DocumentStorage::class, 'document_renderer' => DocumentRenderer::class,
            'document_delivery' => $bindings['document_delivery'], 'cutover_qualification' => BilliumCutoverQualificationPort::class,
            'credit_unit_capability_check' => CreditUnitCapabilityCheck::class, 'credit_account_authority' => CreditAccountAuthorityPort::class,
            'usage_attribution' => UsageAttribution::class, 'collection_consent' => CollectionConsentGuard::class,
        ] as $key => $contract) {
            self::assertInstanceOf($bindings[$key], app($contract));
        }
        foreach (['yookassa', 'bank_transfer'] as $driver) {
            self::assertInstanceOf($bindings['payment_drivers'][$driver], app(PaymentDrivers::class)->resolve($driver, $driver.'.v1'));
        }
        self::assertInstanceOf($bindings['absence_verifiers']['yookassa'], app(ProviderAbsenceVerifier::class));
        self::assertInstanceOf($bindings['fiscal_drivers']['atol'], app(FiscalDrivers::class)->resolve('atol', 'atol.v5'));
        $port = app(BilliumCutoverQualificationPort::class);
        self::assertInstanceOf(BilliumQualifiedMoneyAdapter::class, $port);
        foreach (['XCR', 'credit'] as $currency) {
            try {
                $port->qualifyAdapterParityAndUnits('account', 'reservation', 'usage', 1, $currency, 4, 1);
                self::fail('Accepted '.$currency);
            } catch (UnsupportedMonetaryCurrencyException $e) {
                self::assertSame('billium_cutover_requires_rub', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $port->qualifyAdapterParityAndUnits('account', 'reservation', 'usage', 1, 'RUB', 4, 1);
    }

    public function test_replay_precedes_live_readiness_and_only_new_qualifications_advance_the_head(): void
    {
        $this->startFinancialSession('seller:school:'.Str::uuid());
        $port = app(BilliumCutoverQualificationPort::class);
        $account = (string) Str::uuid();
        $qualify = fn (int $seq, int $amount = 25050) => $port->qualifyAdapterParityAndUnits($account, 'reservation', 'usage', $amount, 'RUB', 2, $seq);
        $head = fn () => (int) DB::connection('commerce')->table('commerce.bil_monetary_qualification_heads')->where('account_id', $account)->value('last_backfill_seq');
        try {
            $qualify(2);
            self::fail('Qualified without an active credit price');
        } catch (\RuntimeException $e) {
            self::assertSame('billium_credit_price_unavailable', $e->getMessage());
        }
        app(BilliumUsageAndRatingSeeder::class)->publishPrices($this->caller, app(PriceVersionStore::class));
        try {
            $qualify(2);
            self::fail('Qualified without a valid release dossier');
        } catch (ProblemException $e) {
            self::assertSame(0, $head());
        }
        $release = $this->signedClaims('release', [$this->caller->installationRef, 'test', config('billium.execution.release_evidence_ref'),
            config('billium.execution.retention_policy_ref')]);
        self::assertFalse($qualify(2)->replayed);
        self::assertSame(2, $head());
        self::assertTrue($qualify(2)->replayed);
        try {
            $qualify(1);
            self::fail('Accepted regression');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('backfill_seq_regression', $e->getMessage());
        }
        self::assertFalse($qualify(5)->replayed);
        config(['edufy-billing-host.expected_spec_revision' => '2026-12']);
        try {
            $qualify(6);
            self::fail('Accepted a revision mismatch');
        } catch (\RuntimeException $e) {
            self::assertSame('billium_capabilities_unavailable', $e->getMessage());
        }
        unlink($release);
        self::assertTrue($qualify(5)->replayed);
        config(['edufy-billing-host.expected_spec_revision' => '2027-01']);
        self::assertTrue($qualify(5)->replayed);
        self::assertSame(5, $head());
        $this->expectExceptionMessage('billium_idempotency_conflict');
        $qualify(5, 99);
    }

    public function test_parallel_lower_sequence_waits_for_the_higher_commit(): void
    {
        $this->startFinancialSession('seller:school:'.Str::uuid());
        app(BilliumUsageAndRatingSeeder::class)->publishPrices($this->caller, app(PriceVersionStore::class));
        $this->signedClaims('release', [$this->caller->installationRef, 'test', config('billium.execution.release_evidence_ref'),
            config('billium.execution.retention_policy_ref')]);
        $account = (string) Str::uuid();
        $worker = new Process([PHP_BINARY, '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [$database, $account, $caller] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            config(['database.connections.commerce' => $database]);
            Illuminate\Support\Facades\DB::purge('commerce');
            $context = new class(new Billium\Core\Data\Runtime\Caller(...$caller)) implements Billium\Core\Contracts\Runtime\CallerContext {
                public function __construct(private $caller) {}
                public function current(): Billium\Core\Data\Runtime\Caller { return $this->caller; }
                public function relayCaller(): Billium\Core\Data\Runtime\Caller { return $this->caller; }
            };
            $app->instance(Billium\Core\Contracts\Runtime\CallerContext::class, $context);
            try {
                $app->make(Billing\Contracts\Cutover\BilliumCutoverQualificationPort::class)
                    ->qualifyAdapterParityAndUnits($account, 'r', 'u', 1, 'RUB', 2, 4);
            } catch (InvalidArgumentException $e) {
                echo $e->getMessage();
                exit($e->getMessage() === 'backfill_seq_regression' ? 0 : 1);
            }
            exit(1);
            PHP], base_path(), input: json_encode([config('database.connections.commerce'), $account, $this->caller], JSON_THROW_ON_ERROR), timeout: 20);
        $started = false;
        DB::listen(function ($event) use ($worker, &$started): void {
            if ($started || ! str_starts_with($event->sql, 'update "commerce"."bil_monetary_qualification_heads"')) {
                return;
            }
            $started = true;
            $worker->start();
            $holderPid = $event->connection->scalar('SELECT pg_backend_pid()');
            $observer = DB::connection($this->fixtureOwner);
            $deadline = time() + 10;
            do {
                if ($observer->scalar('SELECT EXISTS (SELECT FROM pg_stat_activity WHERE ?::int = ANY(pg_blocking_pids(pid)))', [$holderPid])) {
                    return;
                }
                usleep(10000);
            } while ($worker->isRunning() && time() < $deadline);
            self::fail('Second session did not block on the uncommitted account head');
        });
        app(BilliumCutoverQualificationPort::class)->qualifyAdapterParityAndUnits($account, 'r', 'u', 1, 'RUB', 2, 5);
        self::assertTrue($started);
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        self::assertSame('backfill_seq_regression', $worker->getOutput());
    }

    public function test_reconciliation_requires_the_matching_ledger_charge_and_replays_its_original_evidence(): void
    {
        $this->startFinancialSession('seller:school:'.Str::uuid());
        $port = app(BilliumCutoverQualificationPort::class);
        $key = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $reconcile = fn (int $amount) => $port->reconcileExternalMoneyOutcome(...[...$key, 'confirmed_settled', $amount]);
        try {
            $reconcile(100);
            self::fail('Accepted an absent charge');
        } catch (RecordsNotFoundException) {
            self::assertSame(0, DB::connection('commerce')->table('commerce.bil_external_money_reconciliations')->where('account_id', $key[0])->count());
        }
        $evidence = $this->recordSettledCharge(...[...$key, 100]);
        try {
            $reconcile(101);
            self::fail('Accepted a different charge amount');
        } catch (RecordsNotFoundException) {
            self::assertSame(0, DB::connection('commerce')->table('commerce.bil_external_money_reconciliations')->where('account_id', $key[0])->count());
        }
        $first = $reconcile(100);
        self::assertFalse($first->replayed);
        self::assertSame('captured', $first->reservationState);
        self::assertSame($evidence, $first->witnessKind);
        self::assertTrue($reconcile(100)->replayed);
        $this->expectExceptionMessage('billium_idempotency_conflict');
        $reconcile(101);
    }
}
