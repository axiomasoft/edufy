<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Contracts\CreditAccountAuthorityPort;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Infrastructure\BilliumRust\BilliumQualifiedMoneyAdapter;
use Billing\Infrastructure\BilliumRust\CanonicalDigest;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\EdufyCreditAccountAuthority;
use Billing\Tests\Support\CommercePgFixture;
use Edufy\Testing\OwnerRuntimeFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tests\TestCase;

trait BilliumCommerceScenario
{
    private string $sellerRef;

    private string $directory;

    private string $fixtureOwner;

    private function startFinancialSession(string $seller, bool $schemaInstalled = false): void
    {
        CommercePgFixture::install($schemaInstalled);
        $this->fixtureOwner = 'pgsql';
        $this->sellerRef = $seller;
        DB::setDefaultConnection('commerce');
        $this->directory = sys_get_temp_dir().'/p54-'.Str::uuid();
        mkdir($this->directory, 0700);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->directory));
        foreach (['authority', 'dispatch', 'evidence', 'atol-callback'] as $key) {
            file_put_contents($this->directory.'/billing.'.$key.'.key', bin2hex(random_bytes(32)));
        }
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x31", SODIUM_CRYPTO_SIGN_SEEDBYTES));
        config([
            'billium_rust.engine' => EdufyBilliumRustConfig::ENGINE_RUST,
            'billium_rust.installation_ref' => 'p54-'.Str::uuid(),
            'billium_rust.default_seller_ref' => $seller,
            'billium_rust.environment' => 'test',
            'billium_rust.client_kid' => 'edufy-client-test',
            'billium_rust.client_seed' => sodium_bin2hex(str_repeat("\x22", SODIUM_CRYPTO_SIGN_SEEDBYTES)),
            'billium_rust.server_kid' => 'billium-server-test',
            'billium_rust.server_public_key' => sodium_bin2hex(sodium_crypto_sign_publickey($serverPair)),
            'edufy-billing-host.default_seller_ref' => $seller,
            'edufy-billing-host.execution.directory' => $this->directory,
            'edufy-billing-host.rating' => ['credit_block_rub' => '10000.00', 'seat_rub' => '100', 'discounted_seat_rub' => '80', 'base_rub' => '1000'],
        ]);
    }

    private function canonicalActor(): string
    {
        $id = (string) Str::uuid();
        OwnerRuntimeFixture::seedIdentityUser(DB::connection($this->fixtureOwner), $id, 'P54 test actor', $id.'@example.test');

        return $id;
    }

    private function signedClaims(string $kind, array $identity, array $values = []): string
    {
        $digest = hash('sha256', CanonicalDigest::json($identity));
        $claims = ['kind' => $kind, 'identity' => $digest, 'expiresAt' => time() + 300] + $values;
        $signature = hash_hmac('sha256', CanonicalDigest::json($claims), (string) file_get_contents($this->directory.'/billing.authority.key'));
        $file = $this->directory.'/'.$kind.'-'.$digest.'.json';
        file_put_contents($file, json_encode(compact('claims', 'signature'), JSON_THROW_ON_ERROR));

        return $file;
    }

    private function recordSettledCharge(string $account, string $intent, string $operation, int $amount): string
    {
        $evidence = 'evidence:'.hash('sha256', $operation.':'.$amount);
        DB::connection('commerce')->table('commerce.bil_payment_reconcile_projections')->insert([
            'seller_ref' => $this->sellerRef,
            'operation_ref' => $operation,
            'invoice_ref' => 'inv:'.$intent,
            'billing_account_ref' => $account,
            'currency' => 'RUB',
            'observed_state' => 'succeeded',
            'execution_state' => 'succeeded',
            'captured_minor' => $amount,
            'refunded_minor' => 0,
            'allocated_minor' => $amount,
            'evidence_ref' => $evidence,
            'source_seq' => random_int(1, 1_000_000),
        ]);

        return $evidence;
    }
}

final class BilliumCutoverProductionBindingTest extends TestCase
{
    use BilliumCommerceScenario;

    public function test_commerce_production_bindings_and_monetary_currency_boundary(): void
    {
        self::assertInstanceOf(BilliumQualifiedMoneyAdapter::class, app(BilliumCutoverQualificationPort::class));
        self::assertInstanceOf(EdufyCreditAccountAuthority::class, app(CreditAccountAuthorityPort::class));
        $port = app(BilliumCutoverQualificationPort::class);
        foreach (['XCR', 'credit'] as $currency) {
            try {
                $port->qualifyAdapterParityAndUnits('account', 'reservation', 'usage', 1, $currency, 4, 1);
                self::fail('Accepted '.$currency);
            } catch (InvalidArgumentException $e) {
                self::assertSame('billium_cutover_requires_rub', $e->getMessage());
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $port->qualifyAdapterParityAndUnits('account', 'reservation', 'usage', 1, 'RUB', 4, 1);
    }

    public function test_replay_precedes_live_readiness_and_only_new_qualifications_advance_the_head(): void
    {
        $this->startFinancialSession('seller:school:'.Str::uuid());
        $port = app(BilliumCutoverQualificationPort::class);
        $account = (string) Str::uuid();
        $qualify = fn (int $seq, int $amount = 25050) => app(TenantRuntime::class)->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('billing:cutover'), fn () => $port->qualifyAdapterParityAndUnits($account, 'reservation', 'usage', $amount, 'RUB', 2, $seq));
        $head = fn () => (int) DB::connection('commerce')->table('commerce.bil_monetary_qualification_heads')->where('account_id', $account)->value('last_backfill_seq');
        self::assertFalse($qualify(2)->replayed);
        self::assertSame(2, $head());
        self::assertTrue($qualify(2)->replayed);
        try {
            $qualify(1);
            self::fail('Accepted regression');
        } catch (InvalidArgumentException $e) {
            self::assertSame('backfill_seq_regression', $e->getMessage());
        }
        self::assertFalse($qualify(5)->replayed);
        self::assertTrue($qualify(5)->replayed);
        self::assertSame(5, $head());
        $this->expectExceptionMessage('billium_idempotency_conflict');
        $qualify(5, 99);
    }

    public function test_parallel_lower_sequence_waits_for_the_higher_commit(): void
    {
        $this->startFinancialSession('seller:school:'.Str::uuid());
        $account = (string) Str::uuid();
        $worker = new Process([PHP_BINARY, '-r', <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            [$database, $account] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            config(['database.connections.commerce' => $database]);
            Illuminate\Support\Facades\DB::purge('commerce');
            try {
                $app->make(Tenant\Contracts\Runtime\TenantRuntime::class)->run(
                    Tenant\Data\Context\Selection::central(new Tenant\Data\Context\ProfileRef('laravel-scoped', 1)),
                    new Tenant\Data\Context\Purpose('billing:cutover'),
                    static fn () => $app->make(Billing\Contracts\Cutover\BilliumCutoverQualificationPort::class)
                        ->qualifyAdapterParityAndUnits($account, 'r', 'u', 1, 'RUB', 2, 4),
                );
            } catch (InvalidArgumentException $e) {
                echo $e->getMessage();
                exit($e->getMessage() === 'backfill_seq_regression' ? 0 : 1);
            }
            exit(1);
            PHP], base_path(), input: json_encode([config('database.connections.commerce'), $account], JSON_THROW_ON_ERROR), timeout: 20);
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
        app(TenantRuntime::class)->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('billing:cutover'), static fn () => app(BilliumCutoverQualificationPort::class)->qualifyAdapterParityAndUnits($account, 'r', 'u', 1, 'RUB', 2, 5));
        self::assertTrue($started);
        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        self::assertSame('backfill_seq_regression', $worker->getOutput());
    }

    public function test_reconciliation_requires_the_matching_ledger_charge_and_replays_its_original_evidence(): void
    {
        $this->startFinancialSession('seller:school:'.Str::uuid());
        $port = app(BilliumCutoverQualificationPort::class);
        $key = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $reconcile = fn (int $amount) => app(TenantRuntime::class)->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('billing:cutover'), fn () => $port->reconcileExternalMoneyOutcome(...[...$key, 'confirmed_settled', $amount]));
        try {
            $reconcile(100);
            self::fail('Accepted an absent charge');
        } catch (RuntimeException $e) {
            self::assertSame('external_money_evidence_mismatch', $e->getMessage());
            self::assertSame(0, DB::connection('commerce')->table('commerce.bil_external_money_reconciliations')->where('account_id', $key[0])->count());
        }
        $evidence = $this->recordSettledCharge(...[...$key, 100]);
        try {
            $reconcile(101);
            self::fail('Accepted a different charge amount');
        } catch (RuntimeException $e) {
            self::assertSame('external_money_evidence_mismatch', $e->getMessage());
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
