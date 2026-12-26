<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Database\Seeders\TarifflerCatalogSeeder;
use Billing\Infrastructure\Tariffler\Alerts\QuotaThresholdAlertService;
use Billing\Infrastructure\Tariffler\Relay\SourceWindowCloseConsumer;
use Billing\Infrastructure\Tariffler\Relay\WindowPublisher;
use DateTimeImmutable;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Contracts\SchemaValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Storage\StreamStore;
use Tests\TestCase;

require_once __DIR__.'/BilliumCutoverProductionBindingTest.php';

final class OverageRelayToBilliumAndVaulterTest extends TestCase
{
    use BilliumCommerceScenario;

    private const string FROM = '2026-01-01T00:00:00.000000Z';

    private const string TO = '2026-02-01T00:00:00.000000Z';

    public function test_an_empty_window_requires_an_authentic_empty_proof(): void
    {
        $this->startFinancialSession('seller:school:'.Str::uuid7());
        [$window] = $this->registerWindow();
        $publisher = app(WindowPublisher::class);
        self::assertNull($publisher->publish($window, 1));
        $payload = $this->close($window->id, []);
        $this->rejectChange($payload, 'empty_window_proof_digest', str_repeat('a', 64));
        self::assertSame('awaiting_facts', app(SourceWindowCloseConsumer::class)->receive($payload));
        self::assertSame('duplicate', app(SourceWindowCloseConsumer::class)->receive($payload));
        $manifest = $publisher->publish($window, 1);
        self::assertTrue($manifest->zeroBillable);
        self::assertSame('0', json_decode($manifest->payload, true)['input_count']);
        self::assertSame($manifest->digest, $publisher->publish($window, 1)->digest);
        // A second valid signature claiming different facts for the same generation must not overwrite the receipt.
        $conflict = $this->close($window->id, [hash('sha256', 'additional fact')]);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('source_close_conflict');
        app(SourceWindowCloseConsumer::class)->receive($conflict);
    }

    public function test_alerts_deduplicate_each_threshold_and_validate_against_the_v2_contracts(): void
    {
        $this->startFinancialSession('seller:school:'.Str::uuid7());
        app()->call([new TarifflerCatalogSeeder, 'run']);
        $root = dirname(__DIR__, 5).'/contracts';
        $validator = new SchemaValidator($root);
        foreach (['hard_stop', 'prompt_topup', 'postpaid', 'request_ministry_quota'] as $mode) {
            $account = (string) Str::uuid7();
            $window = (string) Str::uuid7();
            app(TenantContext::class)->runFor(new TenantKey('school', $account), function () use ($account, $window, $mode, $root, $validator) {
                foreach (['7999', '8000', '9500', '10000', '10000'] as $used) {
                    app(QuotaThresholdAlertService::class)->evaluate($account, $window, '10000', $used, $mode, '2026-01-01');
                }
                foreach (['billing.burn.threshold', 'billing.balance.low'] as $event) {
                    $rows = DB::table('carrier_outbox')->where(['name' => $event, 'schema_version' => 2])->where('payload->account_ref', $account)->get();
                    self::assertCount(3, $rows);
                    $schema = json_decode(file_get_contents($root.'/commerce/events/'.$event.'/v2.schema.json'));
                    foreach ($rows as $row) {
                        $envelope = clone $schema->examples[0];
                        $envelope->payload = json_decode($row->payload);
                        self::assertSame($mode, $envelope->payload->overage_ux_mode);
                        self::assertSame([], $validator->validate($envelope, $schema->{'$id'}));
                    }
                }
            });
        }
    }

    private function registerWindow(): array
    {
        app()->call([new TarifflerCatalogSeeder, 'run']);
        $space = config('tariffler.space_id');
        $id = (string) Str::uuid7();
        $source = new Ref('edufy', 'service', 'ai');
        $basis = new Ref('edufy', 'wallet', $id);
        $partition = 'ai/'.$id;
        app(RecordSourceInput::class)->registerWindow($space, $id, $id, '2026-01', new DateTimeImmutable(self::FROM),
            new DateTimeImmutable(self::TO), [$basis], [$partition => $source], new Ref('billium', 'seller', $this->sellerRef),
            'test', new Ref('billium', 'source', 'tariffler'));

        return [StreamStore::window(DB::table('trf_stream_windows')->where('id', $id)->sole(), '0'), $source, $basis, $partition];
    }

    private function rejectChange(array $close, string $key, string $value): void
    {
        $close[$key] = $value;
        try {
            app(SourceWindowCloseConsumer::class)->receive($close);
            self::fail('Tampered close accepted');
        } catch (DomainException $e) {
            self::assertSame('invalid_source_signature', $e->getMessage());
        }
    }

    private function close(string $window, array $digests): array
    {
        $key = sodium_crypto_sign_keypair();
        config(['tariffler.source_verification_keys' => json_encode(['test' => base64_encode(sodium_crypto_sign_publickey($key))])]);
        $leaves = [];
        foreach ($digests as $i => $digest) {
            $leaves[] = hash('sha256', chr(0).json_encode([(string) ($i + 1), $digest]), true);
        }
        while (count($leaves) > 1) {
            if (count($leaves) % 2) {
                $leaves[] = end($leaves);
            }
            $leaves = array_map(static fn ($pair) => hash('sha256', chr(1).implode('', $pair), true), array_chunk($leaves, 2));
        }
        $close = ['closed_at' => self::TO, 'empty_window_proof_digest' => $digests ? null : hash('sha256',
            json_encode(['ai.usage.window_closed.empty.v1', $window, 1, 0])), 'facts_count' => count($digests),
            'facts_merkle_digest' => $leaves ? bin2hex($leaves[0]) : null, 'key_id' => 'test',
            'producer_seq_watermark' => count($digests), 'source_generation' => 1, 'window_id' => $window];
        $close['signature'] = base64_encode(sodium_crypto_sign_detached(json_encode($close), sodium_crypto_sign_secretkey($key)));

        return $close;
    }
}
