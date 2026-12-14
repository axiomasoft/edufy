<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Database\Seeders\BilliumUsageAndRatingSeeder;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billing\Infrastructure\Billium\Relay\DeliveryStore;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\RustOverageUsageRelay;
use Billium\Contracts\Contracts\Codec;
use Billium\Laravel\UsageClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use DomainException;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use PDO;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Delivery\DeliveryDigest;

final class OverageSingleFreezeRoundingTest extends TestCase
{
    // billium-overage-and-leaf-ledger.vectors.json is distributed separately from the service.
    private const array TARIFF = [
        'credit_scale' => '10000', 'price_block_size_credits' => '10000',
        'price_per_block_minor_rub' => '1000000', 'rounding_mode' => 'half_up',
    ];

    public function test_exact_quantities_and_half_up_only_on_the_aggregate(): void
    {
        self::assertSame(['ai_credits_overage', '1.2345'], RustOverageUsageRelay::quantity('ai.credits', 'credit', '12345'));
        self::assertSame(['active_seats', '8'], RustOverageUsageRelay::quantity('tariffler.seats', 'seat', '8'));
        self::assertSame(['tutor_consultation_sec', '13'], RustOverageUsageRelay::quantity('tutor.seconds', 'second', '13'));
        self::assertSame(['storage_gb_month', '45'], RustOverageUsageRelay::quantity('tariffler.storage_bytes', 'byte', '45'));
        self::assertSame('123', RustOverageUsageRelay::frozenMinor('12345', self::TARIFF));
        self::assertSame('100', RustOverageUsageRelay::frozenMinor('10000', self::TARIFF));
        self::assertSame('1', RustOverageUsageRelay::frozenMinor(bcadd('25', '25', 0), self::TARIFF));
        self::assertSame('0', RustOverageUsageRelay::frozenMinor('0', self::TARIFF));
        self::assertSame('90071992547410', RustOverageUsageRelay::frozenMinor('9007199254740993', self::TARIFF));
    }

    public function test_leaf_ledger_costs_never_become_billable_facts(): void
    {
        // Known, placeholder, replacement, duplicate, adjustment, orphan, intermediate and final ledger totals.
        foreach (['7', '', '3', '3', '-1', '-1', '7', '9', '0'] as $cost) {
            try {
                RustOverageUsageRelay::quantity('controllm', 'minor_unit', $cost);
                self::fail('Monetary cost reached the usage stream');
            } catch (DomainException $error) {
                self::assertContains($error->getMessage(), ['non_billable_metric', 'invalid_billable_quantity']);
            }
        }
        $this->expectException(DomainException::class);
        RustOverageUsageRelay::quantity('ai.credits', 'RUB', '9');
    }

    public function test_sealed_replacement_is_frozen_once_and_missing_delivery_blocks_the_next_generation(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec(<<<'SQL'
            CREATE TABLE trf_meters (space_id TEXT, id TEXT, meter_key TEXT);
            CREATE TABLE trf_outbox (space_id TEXT, window_id TEXT, id TEXT, out_seq INTEGER, line_key TEXT,
                export_revision INTEGER, payload TEXT, digest TEXT, quantity TEXT);
            CREATE TABLE trf_manifest_deliveries (space_id TEXT, manifest_id TEXT, destination TEXT, receipt_ref TEXT);
            CREATE TABLE trf_window_manifests (space_id TEXT, window_id TEXT, generation INTEGER, digest TEXT);
            SQL);
        $db = new SQLiteConnection($pdo);
        $manager = $this->createStub(DatabaseManager::class);
        $manager->method('connection')->willReturn($db);
        $manager->method('getConnections')->willReturn([$db]);
        $space = '00000000-0000-4000-8000-000000000001';
        $window = '00000000-0000-4000-8000-000000000002';
        $scope = ['space_id' => $space, 'window_id' => $window];
        $db->table('trf_meters')->insert(['space_id' => $space, 'id' => 'meter', 'meter_key' => 'ai.credits']);
        $config = new EdufyBilliumRustConfig(engine: 'rust');
        $seller = $config->defaultSellerRef;
        $http = new Factory;
        $seed = random_bytes(32);
        $public = bin2hex(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
        $keys = new SignatureKeys('server', bin2hex($seed), 'client', $public, 'request');
        $calls = [];
        $http->fake(static function ($request) use (&$calls, $seller, $keys) {
            $command = $request->data()['command'] ?? $request->data()['query'];
            $calls[] = $command['operation'];
            $result = match ($command['operation']) {
                default => self::fail('Unexpected usage command'),
                'closeUsageWindow' => ['receipt' => ['digest' => 'closed-digest']],
                'readWindowSummary' => [
                    'status' => 'closed', 'metricRef' => 'ai_credits_overage', 'windowRef' => $command['input']['windowRef'],
                    'factDigests' => ['sha256:replacement'], 'credits_minor' => '10000', 'tariff' => self::TARIFF,
                ],
                'freezeWindowAggregate' => ['receipt' => ['aggregate' => [
                    'digest' => 'closed-digest', 'money' => ['currency' => 'RUB', 'minor' => '100'],
                ]]],
            };
            $bytes = Codec::forRevision('2027-01')->canonicalize(['seller_ref' => $seller] + $result);

            return Factory::response($bytes, 200, ['Content-Type' => 'application/json', SignatureKeys::HEADER => $keys->sign($bytes)]);
        });
        $usage = new UsageClient(new SignedTransport($http, $config->origin, 'client', bin2hex(random_bytes(32)), 'server',
            $public, $config->transportOptions()));
        $relay = new RustOverageUsageRelay($usage, $config, new EdufyMerchantCredentials, new BilliumUsageAndRatingSeeder, new DeliveryStore);
        $payload = json_encode(['commercial_mapping' => ['billingAccountRef' => 'account', 'sellerRef' => $seller, 'environment' => 'test'],
            'quantity' => '10000', 'line_key' => 'line', 'meter' => 'meter', 'unit' => 'credit'], JSON_THROW_ON_ERROR);
        $db->table('trf_outbox')->insert($scope + ['id' => 'old', 'out_seq' => 1, 'line_key' => 'line', 'export_revision' => 1,
            'payload' => str_replace('10000', '12345', $payload), 'digest' => 'old', 'quantity' => '12345']);
        $digest = hash('sha256', $payload);
        $db->table('trf_outbox')->insert($scope + ['id' => 'out', 'out_seq' => 2, 'line_key' => 'line', 'export_revision' => 2,
            'payload' => $payload, 'digest' => $digest, 'quantity' => '10000']);
        $db->table('trf_manifest_deliveries')->insert(['space_id' => $space, 'manifest_id' => 'out',
            'destination' => 'billium.usage', 'receipt_ref' => $digest.'/sha256:replacement']);
        $effective = DeliveryDigest::pairs([['line', $digest]]);
        $previous = DB::getFacadeRoot();
        DB::swap($manager);
        try {
            foreach ([2, 3] as $generation) {
                $body = json_encode($scope + ['generation' => $generation, 'environment' => 'test', 'seller_ref' => ['external_id' => $seller],
                    'inputs' => [['count' => '2']], 'window_end' => '2026-12-01', 'watermark' => '2026-12-01', 'out_through' => '2',
                    'bills_count' => '1', 'effective_revisions_digest' => $effective], JSON_THROW_ON_ERROR);
                $manifest = new WindowManifest($space, $window, $generation, null, false, '1', '2', $effective, $body, hash('sha256', $body));
                $db->table('trf_window_manifests')->insert($scope + ['generation' => $generation, 'digest' => $manifest->digest]);
                if ($generation === 3) {
                    $db->table('trf_manifest_deliveries')->where('destination', 'billium.usage')->delete();
                    $this->expectException(DomainException::class);
                    $this->expectExceptionMessage('usage_fact_not_acknowledged');
                }
                $relay->bill($manifest);
                $relay->bill($manifest);
            }
        } finally {
            DB::swap($previous);
            self::assertSame(['closeUsageWindow', 'readWindowSummary', 'freezeWindowAggregate'], $calls);
        }
    }
}
