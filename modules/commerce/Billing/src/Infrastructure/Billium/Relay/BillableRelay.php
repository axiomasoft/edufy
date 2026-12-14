<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Relay;

use Billing\Database\Seeders\BilliumUsageAndRatingSeeder;
use Billing\Infrastructure\Billium\Payments\EdufyDispatchEgress;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\RustOverageUsageRelay;
use Billing\Infrastructure\Tariffler\EdufyQualifiedBillingRoute;
use Billium\Contracts\Contracts\Codec;
use Billium\Usage\Contracts\Usage;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;

final readonly class BillableRelay
{
    public function __construct(private BillableFeed $feed, private DeliveryStore $store, private Usage $usage,
        private EdufyQualifiedBillingRoute $routes, private BilliumUsageAndRatingSeeder $catalog) {}

    public function deliver(BillableWindow $window): void
    {
        EdufyDispatchEgress::assertTx0();
        $rust = config('billium_rust.engine') === EdufyBilliumRustConfig::ENGINE_RUST
            ? app(RustOverageUsageRelay::class) : null;
        $cursor = $this->store->cursor($window);
        while ($lines = $this->feed->readAfter($window, $cursor)) {
            foreach ($lines as $line) {
                if ($rust !== null) {
                    $this->store->record($line, $rust->ingest($window, $line));
                    $cursor = $line->outSeq;
                    continue;
                }
                $fact = $this->prepare($window, $line);
                $receipt = $this->usage->submitUsageFact($fact);
                if ($receipt->result !== 'accepted' || $receipt->factDigest !== $fact->digest || $receipt->factId !== $line->lineKey) {
                    throw new DomainException('usage_fact_not_acknowledged');
                }
                $this->store->record($line, $receipt->factDigest);
                $cursor = $line->outSeq;
            }
        }
    }

    public function prepare(BillableWindow $window, BillableLine $line): \Billium\Contracts\Data\Envelopes\UsageFactV2
    {
        $data = json_decode($line->payload, true, flags: JSON_THROW_ON_ERROR);
        $mapping = $data['commercial_mapping'];
        $ref = static fn (array $r): Ref => new Ref($r['namespace'], $r['type'], $r['external_id']);
        $proof = $this->routes->qualify($ref($data['commercial_basis']), $data['meter'], $data['unit'], $ref($mapping['priceRef']));
        if ($proof === null || $proof->version !== $mapping['routeVersion'] || $proof->validUntil <= new DateTimeImmutable
            || !hash_equals($line->digest, hash('sha256', $line->payload)) || $window->seller?->externalId !== $mapping['sellerRef']
            || $window->environment !== $mapping['environment'] || $window->id !== $line->windowId) {
            throw new DomainException('billable_route_unavailable');
        }
        foreach ($proof->commercialMapping as $key => $value) {
            if (($mapping[$key] ?? null) !== $value) {
                throw new DomainException('billable_mapping_conflict');
            }
        }
        $codec = Codec::forRevision('2027-01');
        $metric = $this->catalog->metricDefinition($mapping['sellerRef'], 'ai_credits_overage');
        $start = self::utc($mapping['periodStart']);
        $event = self::utc($data['from']);
        $body = [
            'schema' => 'usage.fact.v2', 'sellerRef' => $mapping['sellerRef'], 'source' => 'tariffler',
            'factId' => $line->lineKey, 'revision' => (int) $line->exportRevision,
            'metricRef' => $metric->metricRef, 'metricVersion' => $metric->metricVersion, 'metricDigest' => $metric->digest,
            'unit' => 'credit', 'attribution' => [
                'subjectRef' => $mapping['subjectRef']['external_id'], 'customerRef' => $mapping['customerRef'],
                'billingAccountRef' => $mapping['billingAccountRef'], 'componentRef' => $mapping['componentRef']['external_id'],
                'agreementRef' => $mapping['agreementRef']['external_id'], 'agreementRevision' => (int) $mapping['agreementRevision'],
                'effectiveAt' => $start, 'attributionVersion' => 'host_snapshot/1',
            ],
            'interval' => ['start' => $start, 'end' => self::utc($mapping['periodEnd'])],
            'eventAt' => $event, 'receivedAt' => self::utc($data['until']),
            'value' => ['kind' => 'decimal', 'quantity' => bcdiv($line->quantity, '10000', 4)],
            'grouping' => [], 'billableStream' => $metric->billableStream,
            'provenance' => ['collector' => 'tariffler', 'sourceRef' => $line->outboxId, 'sourceDigest' => 'sha256:'.$line->digest, 'version' => '1'],
        ];
        if ($line->exportRevision !== '1') {
            $body['correction'] = ['supersedesRevision' => $body['revision'] - 1, 'originalFactDigest' => $this->store->predecessor($line),
                'correctionRef' => $line->outboxId];
        }
        $body['digest'] = $codec->digest($body);
        $fact = $codec->decode($codec->canonicalize($body));
        if (!$fact instanceof \Billium\Contracts\Data\Envelopes\UsageFactV2) {
            throw new DomainException('invalid_usage_fact');
        }

        return $fact;
    }

    private static function utc(string $at): string
    {
        return (new DateTimeImmutable($at))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
