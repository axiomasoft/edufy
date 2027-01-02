<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Infrastructure\BilliumRust\AtolFiscalClient;
use Billing\Infrastructure\BilliumRust\BankStatementImporter;
use Billing\Infrastructure\BilliumRust\BankTransferReconciler;
use Billing\Infrastructure\BilliumRust\CanonicalDigest;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\FiscalPolicyResolver;
use Billing\Infrastructure\BilliumRust\HostAuthorityCredentials;
use Billing\Infrastructure\BilliumRust\ProviderHttpEgress;
use Billing\Infrastructure\BilliumRust\YooKassaAbsenceVerifier;
use Billing\Infrastructure\BilliumRust\YooKassaClient;
use Billing\Presentation\Http\PaymentWebhookController;
use Billing\Tests\Support\SignedBilliumHttpFake;
use Billium\Laravel\Wire\SignedTransport;
use DateTimeImmutable;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

final class BilliumPaymentAndFiscalExecutionTest extends TestCase
{
    private string $directory;

    private string $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/p53-'.bin2hex(random_bytes(10));
        mkdir($this->directory, 0700);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->directory));
        foreach (['authority', 'dispatch', 'absence', 'evidence', 'atol-callback'] as $name) {
            file_put_contents($this->directory.'/billing.'.$name.'.key', str_repeat($name, 32));
        }
        $this->seller = 'seller:edufy_platform';
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x31", SODIUM_CRYPTO_SIGN_SEEDBYTES));
        config([
            'billium_rust.engine' => EdufyBilliumRustConfig::ENGINE_RUST,
            'billium_rust.installation_ref' => 'p53-inst',
            'billium_rust.default_seller_ref' => $this->seller,
            'billium_rust.environment' => 'test',
            'billium_rust.client_kid' => 'edufy-client-test',
            'billium_rust.client_seed' => sodium_bin2hex(str_repeat("\x22", SODIUM_CRYPTO_SIGN_SEEDBYTES)),
            'billium_rust.server_kid' => 'billium-server-test',
            'billium_rust.server_public_key' => sodium_bin2hex(sodium_crypto_sign_publickey($serverPair)),
            'edufy-billing-host.default_seller_ref' => $this->seller,
            'edufy-billing-host.environment' => 'test',
            'edufy-billing-host.execution.callback_seller' => $this->seller,
            'edufy-billing-host.execution.directory' => $this->directory,
        ]);
    }

    private function dossier(string $kind, array $identity, array $values = []): void
    {
        $digest = hash('sha256', CanonicalDigest::json($identity));
        $claims = ['kind' => $kind, 'identity' => $digest, 'expiresAt' => time() + 600] + $values;
        $sig = hash_hmac('sha256', CanonicalDigest::json($claims), str_repeat('authority', 32));
        file_put_contents($this->directory.'/'.$kind.'-'.$digest.'.json', json_encode(['claims' => $claims, 'signature' => $sig], JSON_THROW_ON_ERROR));
    }

    public function test_container_resolves_all_rust_execution_services(): void
    {
        foreach ([
            HostAuthorityCredentials::class,
            ProviderHttpEgress::class,
            FiscalPolicyResolver::class,
            AtolFiscalClient::class,
            YooKassaClient::class,
            YooKassaAbsenceVerifier::class,
            BankStatementImporter::class,
            BankTransferReconciler::class,
        ] as $class) {
            self::assertInstanceOf($class, app($class));
        }
    }

    public function test_s13_rejects_provider_http_egress_inside_sql_transaction(): void
    {
        Http::fake();
        try {
            DB::transaction(fn () => app(ProviderHttpEgress::class)->request('GET', 'https://api.yookassa.ru/v3/payments'));
            self::fail('Expected Tx0 guard');
        } catch (LogicException $e) {
            self::assertStringContainsString('Tx0', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_provider_http_egress_rejects_unlisted_hosts_and_plain_http(): void
    {
        Http::fake();
        foreach (['http://api.yookassa.ru/v3/payments', 'https://evil.example.org/v3/payments', 'https://api.yookassa.ru:8443/v3/payments'] as $url) {
            try {
                app(ProviderHttpEgress::class)->request('GET', $url);
                self::fail('Accepted invalid endpoint '.$url);
            } catch (LogicException $e) {
                self::assertStringContainsString('Invalid provider endpoint', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_atol_fiscal_client_verifies_hmac_callbacks_and_registers_receipts(): void
    {
        $client = app(AtolFiscalClient::class);
        $raw = json_encode(['external_id' => 'ext-1', 'status' => 'done', 'payload' => ['fiscal_document_number' => '321']], JSON_THROW_ON_ERROR);
        $goodSig = hash_hmac('sha256', $raw, str_repeat('atol-callback', 32));
        self::assertTrue($client->authenticated($raw, $goodSig));
        self::assertFalse($client->authenticated($raw, 'bad-sig'));
        self::assertSame('321', AtolFiscalClient::decode($raw)['payload']['fiscal_document_number']);

        Http::fake([
            'https://testonline.atol.ru/possystem/v5/getToken' => Http::response(['token' => 'tok-1']),
            'https://testonline.atol.ru/possystem/v5/group/sell' => Http::response(['uuid' => 'atol-uuid-1', 'status' => 'wait']),
        ]);
        $document = [
            'status' => 'issued',
            'currency' => 'RUB',
            'totalMinor' => 12200,
            'sellerSnapshot' => ['taxId' => '7701234567'],
            'buyerSnapshot' => ['email' => 'buyer@example.test'],
            'linesSnapshot' => [['lineRef' => 'l1', 'componentRef' => 'ai.credits.basic', 'description' => 'AI', 'quantity' => '1']],
            'taxSnapshot' => ['lines' => [['lineRef' => 'l1', 'grossMinor' => 12200, 'taxCode' => 'RU_VAT_22']]],
        ];
        $auth = ['atolLogin' => 'login', 'atolPassword' => 'pass', 'atolGroup' => 'group', 'sno' => 'osn', 'companyEmail' => 'shop@example.org', 'paymentAddress' => 'example.org'];
        $res = $client->registerReceipt('test', 'ext-1', 'sale', 12200, 'RUB', new DateTimeImmutable('2026-01-15T10:00:00Z'), $document, $auth);
        self::assertSame('atol-uuid-1', $res['provider_receipt_id']);
        self::assertSame('submitted', $res['state']);
    }

    public function test_evidence_hmac_rejects_tampered_payload_and_bank_transfer_reconciles_to_rust_observations(): void
    {
        $authority = app(HostAuthorityCredentials::class);
        Storage::fake('local');
        $evidence = $authority->storeEvidence(['sellerRef' => $this->seller], 'yookassa', 'acct', 'evt-1', ['status' => 'succeeded', 'amount' => 100]);
        self::assertSame(['status' => 'succeeded', 'amount' => 100], $authority->verifyEvidence($evidence, 'yookassa', 'acct'));
        $tampered = $evidence;
        $tampered['sanitizedPayload']['material']['amount'] = 1;
        try {
            $authority->verifyEvidence($tampered, 'yookassa', 'acct');
            self::fail('Accepted tampered evidence');
        } catch (DomainException $e) {
            self::assertStringContainsString('Unauthenticated', $e->getMessage());
        }

        $statementBytes = "1CClientBankExchange\nСекцияДокумент=Платежное поручение\nНомер=42\nДата=15.01.2026\nДатаПоступило=15.01.2026\nСумма=122.00\nПолучательСчет=40702810000000000001\nПлательщикИНН=7701234567\nНазначениеПлатежа=Оплата по счёту СЧ-1\nКонецДокумента\nКонецФайла\n";
        $this->dossier('bank-statement', ['p53-inst', $this->seller, 'test', 'acct-1', 'СЧ-1'], [
            'contentBase64' => base64_encode($statementBytes),
            'settlementAccountRef' => '40702810000000000001',
            'documentId' => '15.01.2026/42',
        ]);
        $sent = [];
        $fake = new SignedBilliumHttpFake(
            installationRef: 'p53-inst',
            defaultSellerRef: $this->seller,
            handler: static function ($request) use (&$sent): array {
                $sent[] = $request;

                return ['seller_ref' => 'seller:edufy_platform', 'corroborated' => false];
            },
        );
        $cfg = $fake->config();
        $transport = new SignedTransport($fake->http, $cfg->origin, $cfg->clientKid, $cfg->clientSeed, $cfg->serverKid, $cfg->serverPublicKey, $cfg->transportOptions());
        $reconciler = new BankTransferReconciler($transport, $cfg, $authority);
        self::assertTrue($reconciler->reconcile($this->seller, 'acct-1', 'СЧ-1', '7701234567', 12200, 'op-1'));
        self::assertCount(1, $sent);
        self::assertStringEndsWith('/observations', $sent[0]->url());
        self::assertSame('confirmed', $sent[0]->data()['outcome']);
    }

    public function test_yookassa_webhook_rejects_untrusted_ip_and_forwards_verified_payment_to_rust_observations(): void
    {
        Storage::fake('local');
        $fake = new SignedBilliumHttpFake(
            installationRef: 'p53-inst',
            defaultSellerRef: $this->seller,
            handler: static fn () => ['seller_ref' => 'seller:edufy_platform', 'corroborated' => true],
        );
        $fake->installIntoConfig(['installation_ref' => 'p53-inst', 'default_seller_ref' => $this->seller]);
        $cfg = $fake->config();
        $this->app->singleton(SignedTransport::class, static fn () => new SignedTransport(
            $fake->http, $cfg->origin, $cfg->clientKid, $cfg->clientSeed, $cfg->serverKid, $cfg->serverPublicKey, $cfg->transportOptions(),
        ));
        $raw = json_encode([
            'type' => 'notification',
            'event' => 'payment.succeeded',
            'object' => ['id' => 'yk-123', 'status' => 'succeeded', 'metadata' => ['operation' => 'op-'.Str::uuid7(), 'kind' => 'charge']],
        ], JSON_THROW_ON_ERROR);
        $untrusted = Request::create('/billing/webhooks/yookassa', 'POST', server: ['REMOTE_ADDR' => '192.0.2.1', 'CONTENT_TYPE' => 'application/json'], content: $raw);
        self::assertSame(403, app(PaymentWebhookController::class)($untrusted, 'yookassa')->getStatusCode());

        $payload = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $this->dossier('callback-auth', [$this->seller, $payload['object']['metadata']['operation']], ['shopId' => 'shop', 'secretKey' => 'secret']);
        $metadata = $payload['object']['metadata'] + ['seller_ref' => $this->seller];
        $verified = ['id' => 'yk-123', 'status' => 'succeeded', 'amount' => ['value' => '122.00', 'currency' => 'RUB'], 'metadata' => $metadata];
        Http::fake([
            'https://api.yookassa.ru/v3/payments/yk-123' => Http::sequence()
                ->push(['status' => 'pending'] + $verified)
                ->push(['metadata' => ['operation' => 'another'] + $metadata] + $verified)
                ->push(['metadata' => ['seller_ref' => 'foreign'] + $metadata] + $verified)
                ->push(['amount' => null] + $verified)
                ->push($verified),
        ]);
        $trusted = Request::create('/billing/webhooks/yookassa', 'POST', server: ['REMOTE_ADDR' => '185.71.76.1', 'CONTENT_TYPE' => 'application/json'], content: $raw);
        self::assertTrue(app(PaymentWebhookController::class)($trusted, 'yookassa')->getData(true)['pending']);
        self::assertSame(409, app(PaymentWebhookController::class)($trusted, 'yookassa')->getStatusCode());
        self::assertSame(409, app(PaymentWebhookController::class)($trusted, 'yookassa')->getStatusCode());
        self::assertSame(503, app(PaymentWebhookController::class)($trusted, 'yookassa')->getStatusCode());
        self::assertSame([], $fake->requests);
        $response = app(PaymentWebhookController::class)($trusted, 'yookassa');
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        self::assertTrue($response->getData(true)['duplicate']);
        self::assertCount(1, $fake->requests);
        self::assertStringEndsWith('/observations', $fake->requests[0]->url());
        self::assertSame($metadata['operation'], $fake->requests[0]->data()['operation_ref']);
        self::assertSame('confirmed', $fake->requests[0]->data()['outcome']);
        self::assertSame('12200', $fake->requests[0]->data()['money']['minor']);
    }
}
