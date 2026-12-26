<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Infrastructure\BilliumRust\CanonicalDigest;
use Billing\Infrastructure\BilliumRust\HostAuthorityCredentials;
use Billing\Infrastructure\BilliumRust\RustOverageUsageRelay;
use Billing\Infrastructure\BilliumRust\UsageMetricCatalog;
use Billing\Infrastructure\Tariffler\Relay\DeliveryStore;
use Billing\Tests\Support\SignedBilliumHttpFake;
use Billium\Laravel\UsageClient;
use Billium\Laravel\Wire\SignedTransport;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tests\TestCase;

require_once __DIR__.'/BilliumCutoverProductionBindingTest.php';

final class BilliumUsageRatingOverageInvoiceTest extends TestCase
{
    use BilliumCommerceScenario;

    public function test_full_catalog_defines_all_versioned_rust_usage_metrics_with_stable_digests(): void
    {
        $seller = 'seller:school:'.Str::uuid();
        $catalog = new UsageMetricCatalog;
        self::assertSame([
            'ai_credits_overage',
            'active_seats',
            'tutor_consultation_sec',
            'storage_gb_month',
        ], UsageMetricCatalog::names());

        foreach (UsageMetricCatalog::names() as $name) {
            $first = $catalog->metricDefinition($seller, $name);
            $second = $catalog->metricDefinition($seller, $name);
            self::assertSame($first, $second);
            self::assertSame('usage.metric_version.v1', $first['schema']);
            self::assertSame($seller, $first['sellerRef']);
            self::assertSame($name.'/1', $first['metricVersion']);
            self::assertSame(CanonicalDigest::digest($first), $first['digest']);
        }
        self::assertSame('additive_sum', $catalog->metricDefinition($seller, 'ai_credits_overage')['model']['id']);
        self::assertSame('gauge', $catalog->metricDefinition($seller, 'active_seats')['model']['id']);
        self::assertSame('gauge', $catalog->metricDefinition($seller, 'storage_gb_month')['model']['id']);
    }

    public function test_three_credit_facts_ingest_to_rust_usage_client_and_compute_exact_overage(): void
    {
        $school = (string) Str::uuid();
        $seller = 'seller:school:'.$school;
        $this->startFinancialSession($seller);
        $account = 'acct:school:'.$school;
        $agreement = 'agreement-'.$school;
        $from = '2026-01-01T00:00:00Z';
        $to = '2026-02-01T00:00:00Z';
        $space = (string) Str::uuid();
        $windowId = (string) Str::uuid();
        $meterId = (string) Str::uuid();
        DB::connection('commerce')->table('trf_spaces')->insertOrIgnore([
            'id' => $space, 'seller_namespace' => 'edufy', 'seller_type' => 'school', 'seller_external_id' => $school,
            'environment' => 'test', 'namespace' => 'edufy', 'space_key' => 'u-'.substr($space, 0, 8),
        ]);
        DB::connection('commerce')->table('trf_meters')->insert([
            'space_id' => $space, 'id' => $meterId, 'meter_key' => 'ai.credits',
            'version' => '1', 'unit' => 'credit', 'scale' => 0, 'aggregation' => 'additive',
            'dimension_schema' => '{}', 'handler_id' => 'test', 'handler_version' => '1', 'digest' => str_repeat('a', 64),
        ]);
        $basis = new Ref('edufy', 'wallet', $school);
        $this->signedClaims('tariffler-route', [config('billium_rust.installation_ref'), 'test', $basis->key(), $meterId, 'credit', 'ai_credits_overage'], [
            'sellerRef' => $seller, 'routeVersion' => '1', 'priceVersion' => 1,
            'commercialMapping' => ['billingAccountRef' => $account, 'customerRef' => $school, 'mappingRef' => 'school:'.$school.':1'],
        ]);

        $sent = [];
        $fake = new SignedBilliumHttpFake(
            installationRef: config('billium_rust.installation_ref'),
            defaultSellerRef: $seller,
            handler: static function ($request) use (&$sent, $seller): array {
                $sent[] = $request->data();

                return ['seller_ref' => $seller, 'receipt' => ['operation' => $request->data()['command']['operation']]];
            },
        );
        $cfg = $fake->config();
        $usage = new UsageClient(new SignedTransport($fake->http, $cfg->origin, $cfg->clientKid, $cfg->clientSeed, $cfg->serverKid, $cfg->serverPublicKey, $cfg->transportOptions()));
        $relay = new RustOverageUsageRelay($usage, $cfg, app(HostAuthorityCredentials::class), new UsageMetricCatalog, new DeliveryStore);

        $window = new BillableWindow($space, $windowId, 'part-1', '2026-01', new DateTimeImmutable($from), new DateTimeImmutable($to), 'closed', 1, '0', new Ref('billium', 'seller', $seller), 'test', new Ref('billium', 'source', 'tariffler'));
        $quantitiesMinor = ['1000001', '504999', '1000000'];
        $totalMinor = '0';
        foreach ($quantitiesMinor as $i => $minor) {
            $totalMinor = bcadd($totalMinor, $minor, 0);
            $payload = json_encode([
                'schema' => 'tariffler.billable-line.v1',
                'window_id' => $windowId,
                'space' => $space,
                'line_key' => 'credit-'.$i,
                'out_seq' => (string) ($i + 1),
                'quantity' => $minor,
                'export_revision' => '1',
                'meter' => $meterId,
                'unit' => 'credit',
                'from' => $from,
                'until' => $to,
                'commercial_basis' => ['namespace' => $basis->namespace, 'type' => $basis->type, 'external_id' => $basis->externalId],
                'commercial_mapping' => [
                    'sellerRef' => $seller,
                    'environment' => 'test',
                    'installationRef' => $cfg->installationRef,
                    'billingAccountRef' => $account,
                    'customerRef' => $school,
                    'mappingRef' => 'school:'.$school.':1',
                    'routeVersion' => '1',
                    'priceVersion' => 1,
                    'consentValid' => true,
                    'periodStart' => $from,
                    'periodEnd' => $to,
                    'subjectRef' => ['namespace' => 'edufy', 'type' => 'school', 'external_id' => $school],
                    'componentRef' => ['namespace' => 'billium', 'type' => 'component', 'external_id' => 'ai_credits_overage:'.$agreement],
                    'agreementRef' => ['namespace' => 'billium', 'type' => 'agreement', 'external_id' => $agreement],
                    'agreementRevision' => 1,
                    'priceRef' => ['namespace' => 'billium', 'type' => 'price', 'external_id' => 'ai_credits_overage'],
                ],
            ], JSON_THROW_ON_ERROR);
            $line = new BillableLine($space, (string) Str::uuid(), $windowId, (string) ($i + 1), 'credit-'.$i, new Ref('edufy', 'service', 'ai'), 'fact-'.$i, '1', 'school:'.$school.':1', $minor, $payload, hash('sha256', $payload));
            $digest = $relay->ingest($window, $line);
            self::assertStringStartsWith('sha256:', $digest);
        }

        self::assertCount(3, $sent);
        self::assertSame('2505000', $totalMinor);
        self::assertSame('25050', RustOverageUsageRelay::frozenMinor($totalMinor, [
            'credit_scale' => '10000',
            'price_block_size_credits' => '10000',
            'price_per_block_minor_rub' => '1000000',
            'rounding_mode' => 'half_up',
        ]));
    }
}
