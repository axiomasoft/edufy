<?php

declare(strict_types=1);

namespace Billing\Tests\Feature;

use Billing\Database\Seeders\BilliumDocumentProfilesSeeder;
use Billing\Database\Seeders\BilliumUsageAndRatingSeeder;
use Billing\Database\Seeders\TarifflerCatalogSeeder;
use Billing\Infrastructure\Billium\Documents\VaulterDocumentStorage;
use Billing\Infrastructure\Billium\Relay\BillableRelay;
use Billing\Infrastructure\Billium\Relay\PeriodBilling;
use Billing\Infrastructure\Billium\Relay\SourceWindowCloseConsumer;
use Billing\Infrastructure\Billium\Relay\WindowPublisher;
use Billing\Infrastructure\Clients\Files\HttpDocumentVaultClient;
use Billing\Infrastructure\Tariffler\Alerts\QuotaThresholdAlertService;
use Billium\Contracts\Contracts\Codec;
use Billium\Core\Database\RlsSessionContext;
use Billium\Documents\Contracts\DocumentProfileRegistry;
use Billium\Documents\Contracts\DocumentSeriesRegistry;
use Billium\Documents\Data\DocumentScope;
use Billium\Rating\Contracts\PriceVersionStore;
use Billium\Schedule\Contracts\OccurrenceService;
use Billium\Schedule\Data\Commands\EnsureOccurrence;
use Billium\Schedule\Enums\OccurrencePurpose;
use Billium\Usage\Contracts\Usage;
use DateTimeImmutable;
use DomainException;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Storage\StreamStore;
use Tests\TestCase;

require_once __DIR__.'/BilliumCutoverProductionBindingTest.php';

final class OverageRelayToBilliumAndVaulterTest extends TestCase
{
    use BilliumCommerceScenario;

    private const FROM = '2026-01-01T00:00:00.000000Z';

    private const TO = '2026-02-01T00:00:00.000000Z';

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

    public static function volumes(): array
    {
        return ['50.2500 credits' => [false], 'proven empty' => [true]];
    }

    #[DataProvider('volumes')]
    public function test_a_confirmed_generation_reaches_billium_and_replays_once(bool $empty): void
    {
        $school = (string) Str::uuid7();
        $seller = 'seller:school:'.$school;
        $this->startFinancialSession($seller);
        [$window, $source, $basis, $partition] = $this->registerWindow();
        $space = $window->spaceId;
        $account = 'acct:school:'.$school;
        $agreement = 'agreement-'.$school;
        $component = 'ai_credits_overage:'.$agreement;
        $from = self::FROM;
        $to = self::TO;
        $profile = (string) Str::uuid7();
        $entity = (string) Str::uuid7();
        DB::table('bil_legal_entities')->insert(['id' => $entity, 'owner_type' => 'school', 'owner_id' => $school,
            'entity_kind' => 'llc_private', 'legal_name' => 'Школа', 'inn' => '7701234567', 'kpp' => '770101001',
            'tax_regime' => 'osno', 'status' => 'verified', 'verified_by' => $this->canonicalActor(), 'verified_at' => $from]);
        DB::table('bil_billing_profiles')->insert(['id' => $profile, 'legal_entity_id' => $entity, 'billium_account_ref' => $account,
            'contract_number' => $agreement, 'contact_email' => 'school@example.test', 'created_at' => $from]);
        $catalog = app(BilliumUsageAndRatingSeeder::class);
        $prices = app(PriceVersionStore::class);
        $catalog->publishPrices($this->caller, $prices);
        $catalog->registerMetric($this->caller, app(Usage::class), $catalog->metricDefinition($seller, 'ai_credits_overage'));
        $schedules = app(OccurrenceService::class);
        $catalog->registerSchedule($this->caller, $prices, $schedules, $agreement, new DateTimeImmutable($from));
        $inputs = DB::transaction(function () use ($component) {
            RlsSessionContext::apply(DB::connection(), $this->caller);

            return DB::table('billium_schedule_billing_schedule as s')->join('billium_schedule_billing_schedule_revision as r', 'r.schedule_id', '=', 's.id')
                ->where('s.component_ref', $component)->where('r.revision', 1)->soleValue('r.inputs_digest');
        });
        $occurrence = $schedules->ensureOccurrence(new EnsureOccurrence($seller, 'test', $component, OccurrencePurpose::UsageSettlement,
            new DateTimeImmutable($from), new DateTimeImmutable($to), $component, 1, $inputs))->body()['occurrenceRef'];
        $meter = DB::table('trf_meters')->where(['space_id' => $space, 'meter_key' => 'ai.credits'])->soleValue('id');
        $mappingRef = 'school:'.$profile.':1';
        $commercial = ['billingAccountRef' => $account, 'customerRef' => $school, 'mappingRef' => $mappingRef];
        $this->signedClaims('tariffler-route', [$this->caller->installationRef, 'test', $basis->key(), $meter, 'credit', 'ai_credits_overage'],
            ['sellerRef' => $seller, 'routeVersion' => '1', 'priceVersion' => 1, 'commercialMapping' => $commercial]);
        $publisher = app(WindowPublisher::class);
        if ($empty) {
            app(SourceWindowCloseConsumer::class)->receive($this->close($window->id, []));
            $attribution = ['subjectRef' => $school, 'customerRef' => $school, 'billingAccountRef' => $account,
                'componentRef' => $component, 'agreementRef' => $agreement, 'agreementRevision' => 1,
                'effectiveAt' => $from, 'attributionVersion' => 'host_snapshot/1'];
        } else {
            $digests = array_map(static fn ($i) => hash('sha256', 'input-'.$i), range(1, 10));
            $close = $this->close($window->id, $digests);
            $this->rejectChange($close, 'facts_merkle_digest', str_repeat('a', 64));
            $this->rejectChange($close, 'signature', base64_encode(str_repeat('x', 64)));
            $record = app(RecordSourceInput::class);
            for ($i = 1; $i <= 9; $i++) {
                $record->recordNoUsage($space, $source, new SourcePosition($window->id, $partition, (string) $i, $digests[$i - 1]), 'no_overage');
                if ($i === 8) {
                    self::assertSame('awaiting_facts', app(SourceWindowCloseConsumer::class)->receive($close));
                    self::assertSame('duplicate', app(SourceWindowCloseConsumer::class)->receive($close));
                    self::assertNull($publisher->publish($window, 1));
                }
            }
            self::assertNull($publisher->publish($window, 1));
            $mapping = (object) ($commercial + ['sellerRef' => $seller, 'environment' => 'test', 'installationRef' => $this->caller->installationRef,
                'priceVersion' => 1, 'routeVersion' => '1', 'subjectRef' => new Ref('edufy', 'school', $school),
                'priceRef' => new Ref('billium', 'price', 'ai_credits_overage'), 'agreementRevision' => 1,
                'agreementRef' => new Ref('billium', 'agreement', $agreement), 'componentRef' => new Ref('billium', 'component', $component),
                'periodStart' => $from, 'periodEnd' => $to]);
            $this->recordBillableFact($window, $basis, $source, $partition, $meter, $mapping, $digests[9]);
            $line = app(BillableFeed::class)->readAfter($window)[0];
            $fact = app(BillableRelay::class)->prepare($window, $line);
            self::assertSame('50.2500', $fact->value->quantity);
            $this->signedClaims('usage-window', [$this->caller->installationRef, $seller, 'test', 'tariffler', $fact->digest],
                ['manifestDigest' => 'sha256:'.$close['facts_merkle_digest'], 'profileId' => $profile, 'profileVersion' => 1, 'segment' => 'school',
                    'agreementRevision' => 1, 'componentRef' => $component, 'subjectRef' => $school, 'validFrom' => $from,
                    'validUntil' => $to, 'periodRef' => $window->periodRef, 'periodStart' => $from, 'periodEnd' => $to]);
            $attribution = (array) $fact->attribution;
        }
        $manifest = $publisher->publish($window, 1);
        self::assertSame($empty ? '0' : '1', $manifest->outThrough);
        $digest = 'sha256:'.$manifest->digest;
        $evidence = ['sourceRef' => 'tariffler', 'evidenceSeq' => 1, 'status' => 'complete',
            'rangeStartMicros' => (new DateTimeImmutable($from))->getTimestamp() * 1000000,
            'rangeEndMicros' => (new DateTimeImmutable($to))->getTimestamp() * 1000000,
            'watermarkMicros' => (new DateTimeImmutable($to))->getTimestamp() * 1000000, 'repairOrReplayRef' => $digest];
        $this->signedClaims('window-manifest', [$this->caller->installationRef, $seller, 'test', Codec::forRevision('2027-01')->digest($evidence)],
            ['manifestDigest' => $digest]);
        $party = ['legalName' => 'Школа', 'taxId' => '7701234567', 'kpp' => '770101001', 'legalAddress' => 'Москва',
            'bankName' => 'Банк', 'bik' => '044525225', 'accountNumber' => '40702810000000000001',
            'corrAccount' => '30101810000000000225', 'taxRegime' => 'osno'];
        app(BilliumDocumentProfilesSeeder::class)->register(app(DocumentProfileRegistry::class), app(DocumentSeriesRegistry::class),
            new DocumentScope($seller, 'test'), $party, 1, '2026');
        $this->signedClaims('overage-period', [$this->caller->installationRef, $seller, 'test', $digest], ['evidenceSeq' => 1,
            'accounts' => [['attribution' => $attribution, 'occurrenceRef' => $occurrence, 'inputsDigest' => $inputs,
                'mappingRef' => $mappingRef, 'priceRef' => 'ai_credits_overage', 'priceVersion' => 1, 'unitPriceDecimal' => '1.00',
                'profileRef' => 'ru_b2b_school', 'profileVersion' => 1, 'buyerSnapshot' => $party,
                'documentScope' => ['school_scope_id' => $school], 'templateDigest' => 'accounting-v1', 'rendererDigest' => 'renderer-p54']]]);
        $files = $this->captureVaultUploads();
        app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($manifest, $publisher, $window, $empty, $account) {
            app(PeriodBilling::class)->bill($manifest);
            app(PeriodBilling::class)->bill($publisher->publish($window, 1));
            self::assertSame($empty ? 0 : 1, DB::table('carrier_outbox')->where('name', 'billing.overage.billed')
                ->where('payload->window_id', $window->id)->count());
            DB::transaction(function () use ($account, $empty) {
                RlsSessionContext::apply(DB::connection(), $this->caller);
                self::assertSame($empty ? 0 : 1, DB::table('billium_invoice')->where('seller_ref', $this->caller->sellerRef)
                    ->where('billing_account_ref', $account)->count());
            });
        });
        self::assertSame($empty ? [] : ['invoice', 'act'], $files->getArrayCopy());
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
            new DateTimeImmutable(self::TO), [$basis], [$partition => $source], new Ref('billium', 'seller', $this->caller->sellerRef),
            'test', new Ref('billium', 'source', 'tariffler'));

        return [StreamStore::window(DB::table('trf_stream_windows')->where('id', $id)->sole(), '0'), $source, $basis, $partition];
    }

    private function recordBillableFact(BillableWindow $window, Ref $basis, Ref $source, string $partition, string $meter, object $mapping, string $digest): void
    {
        $snapshot = (string) Str::uuid7();
        $revision = (string) Str::uuid7();
        $args = ['space_id' => $window->spaceId];
        DB::transaction(function () use ($window, $basis, $source, $partition, $meter, $mapping, $digest, $snapshot, $revision, $args) {
            $body = (object) ['original_basis_ref' => $basis->key(), 'commercial_mapping' => $mapping, 'commercial_window_id' => $window->id,
                'windows' => [['id' => $window->id]]];
            DB::table('trf_decision_snapshots')->insert($args + ['id' => $snapshot, 'format_version' => 1, 'effective_at' => self::FROM,
                'known_seq' => 0, 'original_basis_ref' => $basis->key(), 'period_ref' => $window->periodRef,
                'body' => CanonicalJson::encode($body), 'digest' => CanonicalJson::digest($body)]);
            $fact = new UsageFact($source, $revision, null, $meter, 'credit', '502500', new DateTimeImmutable(self::FROM),
                new DateTimeImmutable(self::TO), $basis, positions: [new SourcePosition($window->id, $partition, '10', $digest)]);
            DB::table('trf_usage_revisions')->insert($args + ['id' => $revision, 'source_ref' => $source->key(), 'fact_id' => $revision,
                'revision' => 1, 'snapshot_id' => $snapshot, 'meter_id' => $meter, 'unit' => 'credit', 'quantity' => $fact->quantity,
                'physical_breakdown' => '{}', 'started_at' => self::FROM, 'ended_at' => self::TO, 'evidence_ref' => $basis->key(),
                'digest' => $digest, 'result_body' => '{}']);
            $consent = (string) Str::uuid7();
            $payer = $mapping->subjectRef->key();
            DB::table('trf_consent_windows')->insert($args + ['id' => $consent, 'bucket_key' => $basis->key(),
                'payer_ref' => $payer, 'meter_id' => $meter, 'period_key' => $window->periodRef,
                'starts_at' => self::FROM, 'ends_at' => self::TO, 'calendar_version' => '1',
                'cap_minor' => $fact->quantity, 'used' => $fact->quantity]);
            DB::table('trf_usage_allocations')->insert($args + ['id' => (string) Str::uuid7(), 'usage_revision_id' => $revision,
                'slice_key' => 'overage', 'kind' => 'billable', 'quantity' => $fact->quantity,
                'consent_window_id' => $consent, 'basis_ref' => $basis->key(), 'payer_ref' => $payer]);
            $store = app(StreamStore::class);
            $gate = $store->lockWindow(DB::connection(), $window->spaceId, $window->id);
            $store->recordRevision(DB::connection(), $window->spaceId, [$gate], $fact, $body,
                new CommandEffect(ref: $revision, body: ['billable' => $fact->quantity]));
        });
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

    /** Independent wire producer for a known ordered set of fact digests. */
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

    private function captureVaultUploads(): \ArrayObject
    {
        $calls = new \ArrayObject;
        $root = dirname(__DIR__, 5);
        $operations = json_decode(file_get_contents($root.'/contracts/files/http/v1/operations.json'), true, flags: JSON_THROW_ON_ERROR);
        $response = array_column($operations['operations'], 'examples', 'id')['files.documents.store_immutable']['response']['data']['result'];
        $client = new Client(['handler' => static function (RequestInterface $http) use ($response, $calls) {
            self::assertSame(0, DB::connection('commerce')->transactionLevel());
            $wire = json_decode((string) $http->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $payload = $wire['payload'];
            $bytes = base64_decode($payload['content_base64'], true);
            self::assertStringStartsWith('%PDF-', $bytes);
            self::assertSame(hash('sha256', $bytes), $payload['expected_sha256']);
            self::assertSame('2032-01-01T00:00:00.000000Z', $payload['legal_hold']['requested_until']);
            $calls[] = $payload['document_category'];
            $result = array_replace($response, ['node_id' => (string) Str::uuid7(), 'revision_id' => (string) Str::uuid7(),
                'sha256' => $payload['expected_sha256'], 'size_bytes' => strlen($bytes), 'effective_hold_until' => $payload['legal_hold']['requested_until']]);

            return Create::promiseFor(new Response(200, [], json_encode(['operation_id' => $wire['operation_id'], 'status' => 'done',
                'revision' => 1, 'data' => ['result' => $result]], JSON_THROW_ON_ERROR)));
        }]);
        $previous = getenv('COMMERCE_FILES_ACTOR_CREDENTIAL');
        putenv('COMMERCE_FILES_ACTOR_CREDENTIAL=p54-files-actor');
        $this->beforeApplicationDestroyed(static fn () => putenv($previous === false ? 'COMMERCE_FILES_ACTOR_CREDENTIAL' : 'COMMERCE_FILES_ACTOR_CREDENTIAL='.$previous));
        $this->app->instance(HttpDocumentVaultClient::class, new HttpDocumentVaultClient(
            static fn () => new OwnerEndpoint('commerce', 'files', 'https://files.test', str_repeat('w', 32), testing: true),
            new ContractCatalog($root.'/contracts'), $client));
        $this->app->forgetInstance(VaulterDocumentStorage::class);

        return $calls;
    }
}
