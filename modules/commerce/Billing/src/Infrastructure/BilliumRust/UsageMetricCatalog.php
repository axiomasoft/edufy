<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use DomainException;

/** Canonical Billium-Rust usage metric catalog replacing BilliumUsageAndRatingSeeder. */
final class UsageMetricCatalog
{
    private const array METRICS = [
        'ai_credits_overage' => ['credit', 'tariffler', null],
        'active_seats' => ['seat', 'school', 'max'],
        'tutor_consultation_sec' => ['second', 'tutoring', null],
        'storage_gb_month' => ['byte', 'files', 'max'],
    ];

    /** @return array<string, mixed> */
    public function metricDefinition(string $seller, string $name): array
    {
        if (! isset(self::METRICS[$name])) {
            throw new DomainException('Unknown usage metric '.$name);
        }
        [$unit, $source, $gauge] = self::METRICS[$name];
        $model = $gauge === null ? ['id' => 'additive_sum', 'version' => 1] : [
            'id' => 'gauge', 'version' => 1, 'revisionPolicy' => 'highest_fact_revision',
            'sampleReducer' => $gauge, 'tieBreak' => 'eventAt_source_factId',
        ];
        $body = [
            'schema' => 'usage.metric_version.v1',
            'sellerRef' => $seller,
            'metricRef' => $name,
            'metricVersion' => $name.'/1',
            'unit' => $unit,
            'quantityPrecision' => 'decimal_24_9/1',
            'sourceSelection' => ['sources' => [$source], 'filters' => []],
            'model' => $model,
            'extraction' => ['kind' => 'decimal_field', 'field' => 'quantity'],
            'groupingDimensions' => [],
            'attributionPolicy' => ['id' => 'immutable_host_snapshot', 'version' => 1],
            'effectiveCutoffPolicy' => ['id' => 'event_at', 'version' => 1],
            'correctionPolicy' => ['id' => 'replace_same_fact_revision', 'version' => 1],
            'latePolicy' => ['id' => 'original_period_adjustment', 'version' => 1],
            'finalityPolicy' => ['id' => 'source_watermark', 'version' => 1],
            'billableStream' => [
                'commercialBasisRef' => $name,
                'mode' => 'normalized_net_billable',
                'normalizationRef' => $name.'/1',
                'policy' => 'exclusive_commercial_basis/1',
            ],
        ];
        $body['digest'] = CanonicalDigest::digest($body);

        return $body;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::METRICS);
    }
}
