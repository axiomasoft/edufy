<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\BillingServiceProvider;
use Billing\Contracts\CreditAccountAuthorityPort;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Contracts\Payments\BillingPaymentPort;
use Billing\Infrastructure\BilliumRust\AtolFiscalClient;
use Billing\Infrastructure\BilliumRust\BilliumProjectionConsumer;
use Billing\Infrastructure\BilliumRust\BilliumQualifiedMoneyAdapter;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\EdufyCreditAccountAuthority;
use Billing\Infrastructure\BilliumRust\HostAuthorityCredentials;
use Billing\Infrastructure\BilliumRust\ProviderHttpEgress;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Billing\Infrastructure\BilliumRust\YooKassaClient;
use Billing\Tests\Support\CommercePgFixture;
use Billing\Tests\Support\SignedBilliumHttpFake;
use Billium\Laravel\EventFeedClient;
use Billium\Laravel\Wire\SignedTransport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BilliumWiringAndOutboxTest extends TestCase
{
    public function test_production_boot_bindings_and_migration_custody(): void
    {
        (new SignedBilliumHttpFake)->installIntoConfig();
        self::assertNotEmpty($this->app->getProviders(BillingServiceProvider::class));
        $cfg = app(EdufyBilliumRustConfig::class);
        self::assertSame(EdufyBilliumRustConfig::ENGINE_RUST, $cfg->engine);
        self::assertSame('commerce', $cfg->connection);
        self::assertSame('2027-01', config('edufy-billing-host.expected_spec_revision'));
        foreach (['commerce', 'commerce_maintenance'] as $name) {
            self::assertSame('commerce', DB::connection($name)->getConfig('search_path'));
        }
        self::assertInstanceOf(BilliumRustPaymentFacade::class, app(BillingPaymentPort::class));
        self::assertInstanceOf(BilliumQualifiedMoneyAdapter::class, app(BilliumCutoverQualificationPort::class));
        self::assertInstanceOf(EdufyCreditAccountAuthority::class, app(CreditAccountAuthorityPort::class));
        self::assertInstanceOf(HostAuthorityCredentials::class, app(HostAuthorityCredentials::class));
        self::assertInstanceOf(ProviderHttpEgress::class, app(ProviderHttpEgress::class));
        self::assertInstanceOf(AtolFiscalClient::class, app(AtolFiscalClient::class));
        self::assertInstanceOf(YooKassaClient::class, app(YooKassaClient::class));
        self::assertInstanceOf(PullHostSpiWorker::class, app(PullHostSpiWorker::class));
        self::assertFalse(config('packman.schema.auto_load_migrations'));
        foreach (app('migrator')->paths() as $path) {
            self::assertStringNotContainsString('billium', strtolower($path));
        }
        foreach (['billing:billium-spi-worker', 'billing:project-billium', 'billing:relay-billable-usage', 'billing:seal-quota-window'] as $name) {
            self::assertArrayHasKey($name, Artisan::all());
        }
    }

    public function test_signed_event_feed_projects_and_relays_one_invoice_idempotently(): void
    {
        CommercePgFixture::install();
        $seller = 'seller:edufy_platform';
        $ref = 'rust-'.bin2hex(random_bytes(6));
        $event = [
            'tenant_id' => 'edufy',
            'installation_ref' => 'edufy-test',
            'environment' => 'test',
            'seller_ref' => $seller,
            'journal_seq' => '1',
            'type' => 'invoice.issued',
            'occurred_at' => '2026-12-01T10:00:00.000000Z',
            'payload' => [
                'invoice_ref' => $ref,
                'legal_document_ref' => 'doc:'.$ref,
                'billing_account_ref' => 'acct:'.$ref,
                'economic_ref' => $ref,
                'document_type' => 'invoice',
                'status' => 'issued',
                'currency' => 'RUB',
                'total_minor' => 1000,
            ],
        ];
        $fake = new SignedBilliumHttpFake(handler: static function ($request) use ($event, $seller) {
            $after = $request->data()['after_seq'];

            return [
                'tenant_id' => 'edufy', 'installation_ref' => 'edufy-test', 'environment' => 'test',
                'seller_ref' => $seller, 'after_seq' => $after, 'journal_seq' => '1',
                'events' => $after === '0' ? [$event] : [],
                'completeThroughJournalSeq' => $after === '0' ? '6' : '9',
            ];
        });
        $cfg = $fake->config();
        $transport = new SignedTransport($fake->http, $cfg->origin, $cfg->clientKid, $cfg->clientSeed, $cfg->serverKid, $cfg->serverPublicKey, $cfg->transportOptions());
        $feed = new EventFeedClient($transport);
        $db = DB::connection('commerce');
        $db->table('commerce.bil_projection_cursors')->where('seller_ref', $seller)->delete();
        $consumer = new BilliumProjectionConsumer(
            $db,
            $cfg,
            static fn (string $s, int $after, int $limit): array => $feed->pullDomainEvents($s, $after, $cfg->authorityEpochFor($s), $limit),
        );
        self::assertSame(1, $consumer->consume($seller));
        self::assertSame(1, $consumer->consume($seller));
        $cursor = $db->table('commerce.bil_projection_cursors')->where('seller_ref', $seller)->sole();
        self::assertSame([1, 9], [$cursor->applied_seq, $cursor->complete_through_journal_seq]);
        self::assertSame(1, DB::connection('commerce_maintenance')->table('carrier_outbox')
            ->where('name', 'billing.invoice.issued')
            ->where('payload->aggregateRef', $ref)
            ->count());
    }
}
