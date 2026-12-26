<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Database\Seeders\BilliumUsageAndRatingSeeder;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\Billium\Payments\EdufyMerchantCredentials;
use Billing\Infrastructure\Billium\Relay\DeliveryStore;
use Billium\Contracts\Contracts\Codec;
use Billium\Laravel\UsageClient;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Delivery\DeliveryDigest;

final readonly class RustOverageUsageRelay
{
    public function __construct(
        private UsageClient $usage,
        private EdufyBilliumRustConfig $config,
        private EdufyMerchantCredentials $authority,
        private BilliumUsageAndRatingSeeder $catalog,
        private DeliveryStore $store,
    ) {}

    /** @return array{string,string} Billium metric and exact decimal quantity. */
    public static function quantity(string $meter, string $unit, string $minor): array
    {
        if (! preg_match('/\A(?:0|[1-9][0-9]*)\z/', $minor)) {
            throw new DomainException('invalid_billable_quantity');
        }

        return match ([$meter, $unit]) {
            ['ai.credits', 'credit'] => ['ai_credits_overage', bcdiv($minor, '10000', 4)],
            ['tariffler.seats', 'seat'] => ['active_seats', $minor],
            ['tutor.seconds', 'second'] => ['tutor_consultation_sec', $minor],
            ['tariffler.storage_bytes', 'byte'] => ['storage_gb_month', $minor],
            default => throw new DomainException('non_billable_metric'),
        };
    }

    public function ingest(BillableWindow $window, BillableLine $line): string
    {
        EdufyDispatchEgress::assertTx0();
        $data = json_decode($line->payload, true, flags: JSON_THROW_ON_ERROR);
        $mapping = $data['commercial_mapping'];
        $seller = $window->seller?->externalId;
        if ($seller === null || $seller !== $mapping['sellerRef'] || $window->environment !== $this->config->environment
            || $mapping['environment'] !== $window->environment || $line->spaceId !== $window->spaceId
            || $line->windowId !== $window->id || ! hash_equals($line->digest, hash('sha256', $line->payload))
            || $data['schema'] !== 'tariffler.billable-line.v1' || $data['window_id'] !== $window->id
            || $data['space'] !== $line->spaceId || $data['line_key'] !== $line->lineKey || $data['out_seq'] !== $line->outSeq
            || $data['quantity'] !== $line->quantity || $data['export_revision'] !== $line->exportRevision
            || ($mapping['consentValid'] ?? true) !== true || $mapping['mappingRef'] !== $line->mappingRef) {
            throw new DomainException('billable_mapping_conflict');
        }
        $meter = DB::connection('commerce')->table('trf_meters')
            ->where(['space_id' => $line->spaceId, 'id' => $data['meter']])->soleValue('meter_key');
        [$metricRef, $quantity] = self::quantity($meter, $data['unit'], $line->quantity);
        $ref = static fn (array $r): Ref => new Ref($r['namespace'], $r['type'], $r['external_id']);
        $price = $ref($mapping['priceRef']);
        $claims = $this->authority->claims('tariffler-route', [$this->config->installationRef, $window->environment,
            $ref($data['commercial_basis'])->key(), $data['meter'], $data['unit'], $price->externalId]);
        if ($price->namespace !== 'billium' || $price->type !== 'price' || $claims['sellerRef'] !== $seller
            || $claims['routeVersion'] !== $mapping['routeVersion'] || $claims['priceVersion'] !== $mapping['priceVersion']
            || $mapping['installationRef'] !== $this->config->installationRef) {
            throw new DomainException('billable_route_unavailable');
        }
        foreach (['billingAccountRef', 'customerRef', 'mappingRef'] as $key) {
            if (! isset($mapping[$key]) || $mapping[$key] !== $claims['commercialMapping'][$key]) {
                throw new DomainException('billable_mapping_conflict');
            }
        }
        $metric = $this->catalog->metricDefinition($seller, $metricRef);
        $start = self::utc($mapping['periodStart']);
        // Only the normalized Tariffler quantity crosses this boundary. Never forward a source payload.
        $fact = [
            'schema' => 'usage.fact.v2', 'sellerRef' => $seller, 'source' => 'tariffler',
            'factId' => $line->lineKey, 'revision' => (int) $line->exportRevision,
            'windowRef' => self::windowRef($window->id, $mapping['billingAccountRef'], $metricRef),
            'metricRef' => $metricRef, 'metricVersion' => $metric->metricVersion, 'metricDigest' => $metric->digest,
            'unit' => $metric->unit, 'attribution' => [
                'subjectRef' => $mapping['subjectRef']['external_id'], 'customerRef' => $mapping['customerRef'],
                'billingAccountRef' => $mapping['billingAccountRef'], 'componentRef' => $mapping['componentRef']['external_id'],
                'agreementRef' => $mapping['agreementRef']['external_id'], 'agreementRevision' => (int) $mapping['agreementRevision'],
                'effectiveAt' => $start, 'attributionVersion' => 'host_snapshot/1',
            ],
            'interval' => ['start' => $start, 'end' => self::utc($mapping['periodEnd'])],
            'eventAt' => self::utc($data['from']), 'receivedAt' => self::utc($data['until']),
            'value' => ['kind' => 'decimal', 'quantity' => $quantity], 'grouping' => [],
            'billableStream' => $metric->billableStream,
            'provenance' => ['collector' => 'tariffler', 'sourceRef' => $line->outboxId,
                'sourceDigest' => 'sha256:'.$line->digest, 'version' => '1'],
        ];
        $replacement = $line->exportRevision !== '1';
        if ($replacement) {
            $fact['correction'] = ['supersedesRevision' => $fact['revision'] - 1,
                'originalFactDigest' => $this->store->predecessor($line), 'correctionRef' => $line->outboxId];
        }
        $fact['digest'] = Codec::forRevision('2027-01')->digest($fact);
        $epoch = $this->config->authorityEpochFor($seller);
        $command = 'usage-'.$line->outboxId;
        $response = $replacement
            ? $this->usage->correctUsageFact($seller, $epoch, $command, $fact, $line->outboxId)
            : $this->usage->ingestUsageFacts($seller, $epoch, $command, $line->outboxId, [$fact]);
        if (($response['seller_ref'] ?? null) !== $seller
            || ($response['receipt']['operation'] ?? null) !== ($replacement ? 'correctUsageFact' : 'ingestUsageFacts')) {
            throw new DomainException('usage_fact_not_acknowledged');
        }

        return $fact['digest'];
    }

    /** Called only after WindowPublisher has attested source completeness and sealed delivery evidence. */
    public function bill(WindowManifest $manifest): void
    {
        EdufyDispatchEgress::assertTx0();
        $db = DB::connection('commerce');
        $scope = ['space_id' => $manifest->spaceId, 'window_id' => $manifest->windowId];
        $key = ['space_id' => $manifest->spaceId, 'manifest_id' => $manifest->windowId, 'destination' => 'billium.period.'.$manifest->generation];
        $body = json_decode($manifest->payload, true, flags: JSON_THROW_ON_ERROR);
        $seller = $body['seller_ref']['external_id'];
        if (! hash_equals($manifest->digest, hash('sha256', $manifest->payload))
            || $body['environment'] !== $this->config->environment || $body['space_id'] !== $manifest->spaceId
            || $body['window_id'] !== $manifest->windowId || $body['generation'] !== $manifest->generation
            || empty($body['inputs']) || empty($body['watermark']) || empty($body['window_end'])
            || new DateTimeImmutable($body['watermark']) < new DateTimeImmutable($body['window_end'])
            || ! $db->table('trf_window_manifests')->where($scope + ['generation' => $manifest->generation, 'digest' => $manifest->digest])->exists()) {
            throw new DomainException('unconfirmed_window_manifest');
        }
        $prior = $db->table('trf_manifest_deliveries')->where($key)->value('receipt_ref');
        if ($prior === $manifest->digest) {
            return;
        }
        if ($prior !== null) {
            throw new DomainException('delivery_receipt_conflict');
        }

        $meters = $db->table('trf_meters')->where('space_id', $manifest->spaceId)->pluck('meter_key', 'id');
        $heads = $db->table('trf_outbox as o')
            ->leftJoin('trf_manifest_deliveries as d', static fn ($join) => $join->on('d.space_id', '=', 'o.space_id')
                ->on('d.manifest_id', '=', 'o.id')->where('d.destination', 'billium.usage'))
            ->where(['o.space_id' => $manifest->spaceId, 'o.window_id' => $manifest->windowId])
            ->where('o.out_seq', '<=', $body['out_through'])
            ->whereNotExists(static fn ($newer) => $newer->select('n.export_revision')->from('trf_outbox as n')
                ->whereColumn('n.space_id', 'o.space_id')->whereColumn('n.window_id', 'o.window_id')
                ->whereColumn('n.line_key', 'o.line_key')->whereColumn('n.export_revision', '>', 'o.export_revision')
                ->where('n.out_seq', '<=', $body['out_through']))
            ->orderBy('o.line_key')
            ->select('o.line_key', 'o.digest', 'o.payload', 'o.quantity', 'd.receipt_ref')->cursor();
        $pairs = [];
        $windows = [];
        foreach ($heads as $row) {
            if (! str_starts_with($row->receipt_ref ?? '', $row->digest.'/sha256:')) {
                throw new DomainException('usage_fact_not_acknowledged');
            }
            $data = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            $mapping = $data['commercial_mapping'];
            if ($mapping['sellerRef'] !== $seller || $mapping['environment'] !== $body['environment']
                || $data['quantity'] !== $row->quantity || $data['line_key'] !== $row->line_key) {
                throw new DomainException('billable_mapping_conflict');
            }
            [$metric] = self::quantity($meters[$data['meter']] ?? '', $data['unit'], $row->quantity);
            $ref = self::windowRef($manifest->windowId, $mapping['billingAccountRef'], $metric);
            $windows[$ref] ??= ['metric' => $metric, 'quantity' => '0', 'digests' => []];
            $windows[$ref]['digests'][] = explode('/', $row->receipt_ref, 2)[1];
            $windows[$ref]['quantity'] = bcadd($windows[$ref]['quantity'], $row->quantity, 0);
            $pairs[] = [$row->line_key, $row->digest];
        }
        if ((string) count($pairs) !== $body['bills_count'] || DeliveryDigest::pairs($pairs) !== $body['effective_revisions_digest']) {
            throw new DomainException('billium_aggregate_manifest_mismatch');
        }
        foreach ($windows as $ref => $window) {
            $this->freeze($seller, $ref, $window);
        }
        $deliveries = $db->table('trf_manifest_deliveries');
        if (! $deliveries->insertOrIgnore($key + ['receipt_ref' => $manifest->digest])
            && $deliveries->where($key)->soleValue('receipt_ref') !== $manifest->digest) {
            throw new DomainException('delivery_receipt_conflict');
        }
    }

    private function freeze(string $seller, string $ref, array $window): void
    {
        $epoch = $this->config->authorityEpochFor($seller);
        // An unchanged account in a later generation must replay its previous close and freeze.
        $id = hash('sha256', json_encode([$ref, $window['digests']], JSON_THROW_ON_ERROR));
        $metric = $window['metric'];
        $close = $this->usage->closeUsageWindow($seller, $epoch, 'close-'.$id, [
            'windowRef' => $ref, 'metricRef' => $metric, 'metricVersion' => $metric.'/1',
        ], $id);
        $summary = $this->usage->readWindowSummary($seller, $epoch, $ref);
        if (($summary['seller_ref'] ?? null) !== $seller || ($summary['windowRef'] ?? null) !== $ref
            || ($summary['metricRef'] ?? null) !== $metric || ($summary['factDigests'] ?? null) !== $window['digests']
            || ! in_array($summary['status'] ?? null, ['closed', 'frozen'], true)
            || ($metric === 'ai_credits_overage' && ($summary['credits_minor'] ?? null) !== $window['quantity'])) {
            throw new DomainException('billium_aggregate_manifest_mismatch');
        }
        $frozen = $this->usage->freezeWindowAggregate($seller, $epoch, 'freeze-'.$id, $ref, $id);
        $aggregate = $frozen['receipt']['aggregate'] ?? [];
        if (! isset($aggregate['digest']) || $aggregate['digest'] !== ($close['receipt']['digest'] ?? null)
            || ($metric === 'ai_credits_overage' && (($aggregate['money']['currency'] ?? null) !== 'RUB'
                || ($aggregate['money']['minor'] ?? null) !== self::frozenMinor($window['quantity'], $summary['tariff'])))) {
            throw new DomainException('billium_aggregate_manifest_mismatch');
        }
    }

    /** Verify the frozen receipt once per aggregate, retaining the entire remainder until half-up division. */
    public static function frozenMinor(string $creditsMinor, array $tariff): string
    {
        if (($tariff['rounding_mode'] ?? null) !== 'half_up' || (string) $tariff['credit_scale'] !== '10000'
            || ! preg_match('/\A[0-9]+\z/', $creditsMinor)
            || ! preg_match('/\A[0-9]+\z/', (string) $tariff['price_per_block_minor_rub'])
            || ! preg_match('/\A[1-9][0-9]*\z/', (string) $tariff['price_block_size_credits'])) {
            throw new DomainException('invalid_overage_tariff');
        }
        $numerator = bcmul($creditsMinor, (string) $tariff['price_per_block_minor_rub'], 0);
        $denominator = bcmul('10000', (string) $tariff['price_block_size_credits'], 0);

        return bcdiv(bcadd($numerator, bcdiv($denominator, '2', 0), 0), $denominator, 0);
    }

    private static function windowRef(string $window, string $account, string $metric): string
    {
        return 'usage-'.hash('sha256', json_encode([$window, $account, $metric], JSON_THROW_ON_ERROR));
    }

    private static function utc(string $at): string
    {
        return (new DateTimeImmutable($at))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
