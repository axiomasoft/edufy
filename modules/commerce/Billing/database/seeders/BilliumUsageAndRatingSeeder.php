<?php

declare(strict_types=1);

namespace Billing\Database\Seeders;

use Billium\Collection\Contracts\DunningPolicyService;
use Billium\Collection\Data\CollectionScope;
use Billium\Collection\Data\DunningPolicyStepDefinition;
use Billium\Collection\Data\RegisterDunningPolicyVersion;
use Billium\Collection\Enums\CollectionChannel;
use Billium\Collection\Enums\DeclineCategory;
use Billium\Contracts\Contracts\Codec;
use Billium\Contracts\Data\Envelopes\MetricVersion;
use Billium\Contracts\Exceptions\ProblemException;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Core\Data\Runtime\Caller;
use Billium\Core\Database\RlsSessionContext;
use Billium\Rating\Contracts\PriceVersionStore;
use Billium\Rating\Data\Pricing\FixedTerms;
use Billium\Rating\Data\Pricing\GraduatedTerms;
use Billium\Rating\Data\Pricing\PerUnitTerms;
use Billium\Rating\Data\Pricing\PriceVersion;
use Billium\Rating\Data\Pricing\QuantityRules;
use Billium\Rating\Data\Pricing\Tier;
use Billium\Rating\Enums\IncrementMode;
use Billium\Rating\Enums\RoundingMode;
use Billium\Rating\Enums\RoundingStage;
use Billium\Rating\Enums\StrategyId;
use Billium\Rating\Internal\Canonical\CanonicalJson;
use Billium\Schedule\Contracts\OccurrenceService;
use Billium\Schedule\Data\Commands\ApplyScheduleRevision;
use Billium\Schedule\Data\PeriodPolicy;
use Billium\Schedule\Data\ScheduleRevisionTerms;
use Billium\Usage\Contracts\Usage;
use Billium\Usage\Data\SourceFinalityContract;
use Billium\Usage\Enums\LatePolicy;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class BilliumUsageAndRatingSeeder extends Seeder
{
    private const array METRICS = [
        'ai_credits_overage' => ['credit', 'tariffler', null],
        'active_seats' => ['seat', 'school', 'max'],
        'tutor_consultation_sec' => ['second', 'tutoring', null],
        'storage_gb_month' => ['byte', 'files', 'max'],
    ];

    public function run(CallerContext $callers, Usage $usage, PriceVersionStore $prices, DunningPolicyService $collection, OccurrenceService $schedules): void
    {
        $caller = $callers->current();
        // Validate the whole metric catalog against the pinned wire revision before writing any part of it.
        $metrics = array_map(fn (string $name) => $this->metricDefinition($caller->sellerRef, $name), array_keys(self::METRICS));
        $this->publishPrices($caller, $prices);
        $this->registerDunning(new CollectionScope($caller->sellerRef, $caller->environment), $collection);
        foreach (config('edufy-billing-host.rating.agreements', []) as $agreement) {
            $this->registerSchedule($caller, $prices, $schedules, $agreement['agreement_ref'], new DateTimeImmutable($agreement['start']));
        }
        foreach ($metrics as $metric) {
            $this->registerMetric($caller, $usage, $metric);
        }
    }

    public function metricDefinition(string $seller, string $name): MetricVersion
    {
        [$unit, $source, $gauge] = self::METRICS[$name];
        $codec = Codec::forRevision('2027-01');
        $model = $gauge === null ? ['id' => 'additive_sum', 'version' => 1] : [
            'id' => 'gauge', 'version' => 1, 'revisionPolicy' => 'highest_fact_revision',
            'sampleReducer' => $gauge, 'tieBreak' => 'eventAt_source_factId',
        ];
        $body = [
            'schema' => MetricVersion::SCHEMA, 'sellerRef' => $seller, 'metricRef' => $name,
            'metricVersion' => $name.'/1', 'unit' => $unit, 'quantityPrecision' => 'decimal_24_9/1',
            'sourceSelection' => ['sources' => [$source], 'filters' => []], 'model' => $model,
            'extraction' => ['kind' => 'decimal_field', 'field' => 'quantity'], 'groupingDimensions' => [],
            'attributionPolicy' => ['id' => 'immutable_host_snapshot', 'version' => 1],
            'effectiveCutoffPolicy' => ['id' => 'event_at', 'version' => 1],
            'correctionPolicy' => ['id' => 'replace_same_fact_revision', 'version' => 1],
            'latePolicy' => ['id' => 'original_period_adjustment', 'version' => 1],
            'finalityPolicy' => ['id' => 'source_watermark', 'version' => 1],
            'billableStream' => ['commercialBasisRef' => $name, 'mode' => 'normalized_net_billable',
                'normalizationRef' => $name.'/1', 'policy' => 'exclusive_commercial_basis/1'],
        ];
        $body['digest'] = $codec->digest($body);
        try {
            return $codec->decode($codec->canonicalize($body));
        } catch (ProblemException $error) {
            throw new DomainException('Billium 2027-01 rejected metric '.$name.' ('.($gauge ?? 'additive_sum').')', previous: $error);
        }
    }

    public function registerMetric(Caller $caller, Usage $usage, MetricVersion $metric): void
    {
        [, $source, $gauge] = self::METRICS[$metric->metricRef];
        $codec = Codec::forRevision('2027-01');
        $usage->registerMetric($metric);
        $db = DB::connection(config('billium.connection'));
        $db->transaction(function () use ($db, $caller, $metric, $source, $gauge, $codec): void {
            RlsSessionContext::apply($db, $caller);
            $scope = ['seller_ref' => $caller->sellerRef, 'environment' => $caller->environment];
            $contract = new SourceFinalityContract($source.'.window_manifest', 1, [$source], 0, LatePolicy::AcceptAdjust, true);
            $contracts = $db->table('commerce.billium_usage_source_finality_contract');
            $identity = $scope + ['contract_ref' => $contract->contractRef, 'version' => $contract->version];
            $digest = $codec->digest($contract->payload());
            $contracts->insertOrIgnore($identity + ['required_sources' => json_encode($contract->requiredSources, JSON_THROW_ON_ERROR),
                'late_grace_micros' => 0, 'post_final_policy' => 'accept_adjust', 'reopen_allowed' => true, 'contract_digest' => $digest]);
            if ($contracts->where($identity)->value('contract_digest') !== $digest) {
                throw new DomainException('source_finality_contract_conflict');
            }
            $policy = $scope + ['metric_ref' => $metric->metricRef, 'metric_version' => $metric->metricVersion,
                'metric_definition_digest' => $metric->digest, 'semantics' => $gauge === null ? 'additive' : 'gauge',
                'algorithm_id' => $gauge === null ? 'additive_sum' : 'gauge_'.$gauge, 'algorithm_version' => 1,
                'gauge_policy' => $gauge, 'missing_initial' => 'refuse', 'carry_forward' => false,
                'time_weight_unit_seconds' => null,
                'quantity_scale' => $metric->unit === 'credit' ? 4 : 0, 'rounding_mode' => 'half_up', 'allow_negative' => false,
                'finality_contract_ref' => $contract->contractRef, 'finality_contract_version' => 1, 'cross_source_identity_policy' => 'shared'];
            $policies = $db->table('commerce.billium_usage_aggregation_policy');
            $policies->insertOrIgnore($policy);
            if (! $policies->where($policy)->exists()) {
                throw new DomainException('usage_aggregation_policy_conflict');
            }
        });
    }

    public function publishPrices(Caller $caller, PriceVersionStore $prices): void
    {
        $rates = config('edufy-billing-host.rating');
        foreach (['credit_block_rub', 'seat_rub', 'discounted_seat_rub', 'base_rub'] as $key) {
            if (! is_string($rates[$key]) || ! preg_match('/^\d+(\.\d{1,2})?$/D', $rates[$key])) {
                throw new DomainException('Missing approved RUB price: '.$key);
            }
        }
        $catalog = [
            ['ai_credits_overage', StrategyId::PerUnit, 'credit', new PerUnitTerms($rates['credit_block_rub'])],
            ['active_seats', StrategyId::TieredGraduated, 'seat', new GraduatedTerms([
                new Tier(0, '0', '100', $rates['seat_rub'], '0'),
                new Tier(1, '100', null, $rates['discounted_seat_rub'], '0'),
            ])],
            ['base_subscription', StrategyId::Fixed, 'seat', new FixedTerms($rates['base_rub'], 'per_component_occurrence')],
        ];
        foreach ($catalog as [$ref, $strategy, $unit, $terms]) {
            $credit = $unit === 'credit';
            // The aggregate is already a decimal credit quantity. Preserve all four fractional
            // digits after the 1/10000 conversion by pricing a block at eight decimal places.
            $draft = new PriceVersion($caller->sellerRef, $ref, 1, $strategy, $credit ? 2 : 1, 'RUB', 2, 'ISO4217-2026-10',
                $unit, new QuantityRules($credit ? 8 : 0, '1', $credit ? '10000' : '1', '1', IncrementMode::None),
                $terms, RoundingMode::HalfUp, RoundingStage::AfterTax, 'named_boundaries/1', null, '');
            $price = new PriceVersion(...(['termsDigest' => CanonicalJson::termsDigest($draft)] + get_object_vars($draft)));
            $prices->publish($price, 'edufy.price.'.$ref.'/1');
        }
    }

    public function registerSchedule(Caller $caller, PriceVersionStore $prices, OccurrenceService $schedules,
        string $agreement, DateTimeImmutable $start): void
    {
        foreach (['base_subscription' => 'advance', 'ai_credits_overage' => 'arrears'] as $priceRef => $timing) {
            $price = $prices->find($priceRef, 1) ?? throw new DomainException('Missing schedule price '.$priceRef);
            $component = $priceRef.':'.$agreement;
            $terms = new ScheduleRevisionTerms($caller->sellerRef, $caller->environment, $agreement, $component, 1, 0,
                $start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),
                new PeriodPolicy('Etc/UTC', 'month', chargeTiming: $timing), $priceRef.'/1', $price->termsDigest, $component, 1,
                $timing === 'advance' ? 'recurring_charge' : 'usage_settlement');
            $schedules->applyScheduleRevision(new ApplyScheduleRevision($caller->sellerRef, $caller->environment,
                $component, 0, 0, 1, $terms, $start, $terms->digest(), 'edufy.schedule.'.$component.'/1'));
        }
    }

    private function registerDunning(CollectionScope $scope, DunningPolicyService $collection): void
    {
        $collection->registerPolicyVersion(new RegisterDunningPolicyVersion('edufy.b2c/1', $scope, 'edufy.b2c', 1,
            [CollectionChannel::SavedMethod], [
                new DunningPolicyStepDefinition(1, CollectionChannel::SavedMethod, 3 * 86400),
                new DunningPolicyStepDefinition(2, CollectionChannel::SavedMethod, 4 * 86400),
                new DunningPolicyStepDefinition(3, CollectionChannel::SavedMethod, 7 * 86400),
            ], 3, 1, [DeclineCategory::InsufficientFunds, DeclineCategory::SoftDecline], 15 * 86400));
        $collection->registerPolicyVersion(new RegisterDunningPolicyVersion('edufy.manual/1', $scope, 'edufy.manual', 1,
            [CollectionChannel::PaymentLink], [new DunningPolicyStepDefinition(1, CollectionChannel::PaymentLink, 0,
                sendNotification: true, notificationTemplateRef: 'billing.manual_escalation')], 1, 1, [], 14 * 86400));
    }
}
