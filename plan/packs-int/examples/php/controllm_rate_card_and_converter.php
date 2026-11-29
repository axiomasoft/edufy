<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Math;

use ControLLM\Contracts\Data\BillingMode;
use ControLLM\Contracts\Data\ClampingPlan;
use ControLLM\Contracts\Data\ConversionMode;
use ControLLM\Contracts\Data\CreditPolicy;
use ControLLM\Contracts\Data\DualValuation;
use ControLLM\Contracts\Data\ExactMonetaryAmount;
use ControLLM\Contracts\Data\NormalizedUsage;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Data\ReceiptOutcome;
use ControLLM\Contracts\Data\UpperBoundRequest;
use ControLLM\Contracts\Data\UsageReceipt;
use ControLLM\Contracts\Exceptions\UnprovableUpperBoundException;
use InvalidArgumentException;
use OverflowException;

/**
 * Эталон P2.2 (Canonical v3.0: A2 #5, #6, #20, #22, #40):
 * Детерминированный калькулятор ControLLM на чистом BCMath (0 float, 0 unsafe (int) cast!).
 *
 * ЗАФИКСИРОВАННЫЕ ИНВАРИАНТЫ:
 * 1. `markupBps` = аддитивная наценка в базисных пунктах `0..100_000`:
 *    множитель `(10000 + markupBps) / 10000` (0 => 1.0000x, 1 => 1.0001x, 10000 => 2.0000x).
 * 2. Все денежные суммы (COGS) вычисляются и хранятся в PostgreSQL `NUMERIC(30,8)` (до 22 целых цифр,
 *    сохраняет суб-микро `0.00000001 USD` Agelto), а pre-flight upper-bound cap проверяется ДО любого
 *    внешнего эффекта (`<= 10^15 micros` / `<= 10^28 credits minor`).
 * 3. Явное поведение при `usage === null` для ВСЕХ 3 политик конвертации:
 *    - `reference_model_anchor` и `cost_multiplier`: конвертируют `confirmed_amount` напрямую;
 *    - `explicit_per_model_weights`: использует `cost_multiplier_fallback` с карты ИЛИ возвращает
 *      `reconciliationRequired = true` (`billableCreditsMinor = null`) — НИКОГДА не выдумывает токены!
 * 4. `ceilMs(string $seconds): string` сохраняет всю дробную точность (`0.0001` s -> `'1'` ms).
 */
final class DualValuationCalculator
{
    public const string MAX_PREFLIGHT_PROVIDER_COST_MICROS = '1000000000000000'; // 10^15 micros (Agelto cap)

    public const string MAX_PREFLIGHT_CREDITS_MINOR = '10000000000000000000000000000'; // 10^28 credits minor

    private const string NUMERIC_INT_PATTERN = '/^[0-9]{1,38}$/D';

    private const string AMOUNT_30_8_PATTERN = '/^[0-9]{1,22}(?:\.[0-9]{1,8})?$/D';

    private const string SECONDS_DECIMAL_PATTERN = '/^[0-9]{1,18}(?:\.[0-9]+)?$/D';

    /** @var list<string> */
    private const array REQUIRED_EXPLICIT_WEIGHT_KEYS = [
        'input_per_million_minor',
        'cached_input_per_million_minor',
        'cache_write_per_million_minor',
        'output_per_million_minor',
        'reasoning_per_million_minor',
        'embedding_per_million_minor',
        'audio_input_per_minute_minor',
        'audio_output_per_minute_minor',
        'per_image_minor',
        'per_ocr_page_minor',
        'storage_per_token_hour_minor',
        'fixed_call_minor',
        'cache_create_minor',
    ];

    public function evaluate(RateCardSnapshot $snapshot, CreditPolicy $policy, NormalizedUsage $usage): DualValuation
    {
        $entry = $snapshot->entry;

        $providerCostMicros = $this->computeProviderCostMicros($entry, $usage);
        $providerCostAmount30_8 = bcdiv($providerCostMicros, '1000000', 8);
        $billableCreditsMinor = $this->convertToCreditsMinor($entry, $policy, $usage, $providerCostAmount30_8);

        return new DualValuation(
            providerCostMicros: $providerCostMicros,
            providerCostAmount30_8: $providerCostAmount30_8,
            providerCurrency: $snapshot->currency,
            billableCreditsMinor: $billableCreditsMinor,
            creditScale: $policy->creditScale,
            rateCardDigest: $snapshot->digest,
            creditPolicyVersion: $policy->version,
            reconciliationRequired: false,
        );
    }

    /**
     * Pre-flight проверка доказанной верхней границы ДО любого внешнего эффекта (A2 #22).
     */
    public function assertPreFlightBounds(DualValuation $valuation): void
    {
        if (bccomp($valuation->providerCostMicros, self::MAX_PREFLIGHT_PROVIDER_COST_MICROS, 0) > 0) {
            throw new OverflowException(
                "Pre-flight provider cost bound {$valuation->providerCostMicros} micros exceeds cap "
                .self::MAX_PREFLIGHT_PROVIDER_COST_MICROS.'.'
            );
        }
        if (
            $valuation->billableCreditsMinor !== null
            && bccomp($valuation->billableCreditsMinor, self::MAX_PREFLIGHT_CREDITS_MINOR, 0) > 0
        ) {
            throw new OverflowException(
                "Pre-flight credits minor bound {$valuation->billableCreditsMinor} exceeds cap "
                .self::MAX_PREFLIGHT_CREDITS_MINOR.'.'
            );
        }
    }

    /**
     * Оценка по подтверждённой провайдером денежной сумме в NUMERIC(30,8) (в т.ч. суб-микро `0.00000001 USD`,
     * валидный нулевой исход `'0.00000000'` и квитанции AgentHub с `usage === null`).
     *
     * @param  numeric-string  $confirmedCostAmount30_8
     */
    public function evaluateFromConfirmedCost(
        RateCardSnapshot $snapshot,
        CreditPolicy $policy,
        string $confirmedCostAmount30_8,
        ?NormalizedUsage $usage = null,
    ): DualValuation {
        if (preg_match(self::AMOUNT_30_8_PATTERN, $confirmedCostAmount30_8) !== 1) {
            throw new InvalidArgumentException("Invalid NUMERIC(30,8) monetary amount: {$confirmedCostAmount30_8}");
        }

        $normalizedAmount = bcadd($confirmedCostAmount30_8, '0', 8);
        $providerCostMicros = self::ceilDiv(bcmul($normalizedAmount, '100000000', 0), '100');

        if ($policy->conversionMode === ConversionMode::ExplicitPerModelWeights && $usage === null) {
            if ($policy->costMultiplierFallback !== null) {
                $scaleFactor = bcpow('10', (string) $policy->creditScale, 0);
                $costNano100 = bcmul($normalizedAmount, '100000000', 0);
                $billableCreditsMinor = $this->convertByCostMultiplierParams(
                    creditPriceMicros: $policy->costMultiplierFallback->creditPriceMicros,
                    markupBps: $policy->costMultiplierFallback->markupBps,
                    costNano100: $costNano100,
                    scaleFactor: $scaleFactor,
                );

                return new DualValuation(
                    providerCostMicros: $providerCostMicros,
                    providerCostAmount30_8: $normalizedAmount,
                    providerCurrency: $snapshot->currency,
                    billableCreditsMinor: $billableCreditsMinor,
                    creditScale: $policy->creditScale,
                    rateCardDigest: $snapshot->digest,
                    creditPolicyVersion: $policy->version,
                    reconciliationRequired: false,
                );
            }

            // НИКОГДА не выдумываем фейковые счётчики токенов при usage=null без fallback:
            // возвращаем явный флаг reconciliationRequired=true с billableCreditsMinor=null!
            return new DualValuation(
                providerCostMicros: $providerCostMicros,
                providerCostAmount30_8: $normalizedAmount,
                providerCurrency: $snapshot->currency,
                billableCreditsMinor: null,
                creditScale: $policy->creditScale,
                rateCardDigest: $snapshot->digest,
                creditPolicyVersion: $policy->version,
                reconciliationRequired: true,
            );
        }

        $billableCreditsMinor = $this->convertToCreditsMinor($snapshot->entry, $policy, $usage, $normalizedAmount);

        return new DualValuation(
            providerCostMicros: $providerCostMicros,
            providerCostAmount30_8: $normalizedAmount,
            providerCurrency: $snapshot->currency,
            billableCreditsMinor: $billableCreditsMinor,
            creditScale: $policy->creditScale,
            rateCardDigest: $snapshot->digest,
            creditPolicyVersion: $policy->version,
            reconciliationRequired: false,
        );
    }

    /** @return numeric-string */
    public function computeProviderCostMicros(RateCardEntry $e, NormalizedUsage $u): string
    {
        if ($e->billingMode !== BillingMode::MeteredApi) {
            return '0'; // CLI-подписка (AgentHub) или BYOK имеют 0 инкрементальных COGS
        }

        $cachedRate = (string) ($e->cachedInputPerMillionMicros ?? $e->inputPerMillionMicros);
        $cacheWriteRate = (string) ($e->cacheWritePerMillionMicros ?? $e->inputPerMillionMicros);

        $effectiveOutput = (string) $u->outputTokens;
        $effectiveReasoning = (string) $u->reasoningTokens;
        if ($e->thinkingIncludedInOutput) {
            $effectiveOutput = bcadd($effectiveOutput, $effectiveReasoning, 0);
            $effectiveReasoning = '0';
        }

        $tokenNum = '0';
        $tokenNum = bcadd($tokenNum, bcmul((string) $u->uncachedInputTokens, (string) $e->inputPerMillionMicros, 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul((string) $u->cachedInputTokens, $cachedRate, 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul((string) $u->cacheWriteTokens, $cacheWriteRate, 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul($effectiveOutput, (string) $e->outputPerMillionMicros, 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul($effectiveReasoning, (string) $e->reasoningPerMillionMicros, 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul((string) $u->embeddingTokens, (string) $e->embeddingPerMillionMicros, 0), 0);
        $tokenMicros = self::ceilDiv($tokenNum, '1000000');

        $audioInMicros = self::ceilDiv(bcmul((string) $u->audioInputMs, (string) $e->audioInputPerMinuteMicros, 0), '60000');
        $audioOutMicros = self::ceilDiv(bcmul((string) $u->audioOutputMs, (string) $e->audioOutputPerMinuteMicros, 0), '60000');

        $unitMicros = '0';
        $unitMicros = bcadd($unitMicros, bcmul((string) $u->imageUnits, (string) $e->perImageMicros, 0), 0);
        $unitMicros = bcadd($unitMicros, bcmul((string) $u->ocrPages, (string) $e->perOcrPageMicros, 0), 0);
        $unitMicros = bcadd($unitMicros, bcmul((string) $u->cacheStorageTokenHours, (string) $e->storagePerTokenHourMicros, 0), 0);
        $unitMicros = bcadd($unitMicros, (string) $e->fixedCallMicros, 0);
        $unitMicros = bcadd($unitMicros, (string) $e->cacheCreateMicros, 0);

        return bcadd(bcadd($tokenMicros, bcadd($audioInMicros, $audioOutMicros, 0), 0), $unitMicros, 0);
    }

    /**
     * Точное потолочное преобразование длительности в секундах (строка) в миллисекунды БЕЗ float и БЕЗ
     * усечения дробной части (`bcmul($sec, '1000', 0)` запрещён — A2 #40!).
     * Примеры: '0' -> '0', '0.0000' -> '0', '0.0001' -> '1', '0.001' -> '1', '0.0011' -> '2', '1.2345' -> '1235'.
     *
     * @return numeric-string
     */
    public static function ceilMs(string $seconds): string
    {
        if (preg_match(self::SECONDS_DECIMAL_PATTERN, $seconds) !== 1) {
            throw new InvalidArgumentException("Invalid non-negative decimal seconds string: {$seconds}");
        }

        $parts = explode('.', $seconds, 2);
        $wholeSeconds = ltrim($parts[0], '0');
        $wholeSeconds = $wholeSeconds === '' ? '0' : $wholeSeconds;
        $fraction = $parts[1] ?? '';

        $baseMs = bcmul($wholeSeconds, '1000', 0);
        if ($fraction === '' || rtrim($fraction, '0') === '') {
            return $baseMs;
        }

        $msPart = substr(str_pad($fraction, 3, '0'), 0, 3);
        $remainder = substr($fraction, 3);
        $msInt = ltrim($msPart, '0');
        $msInt = $msInt === '' ? '0' : $msInt;

        $totalMs = bcadd($baseMs, $msInt, 0);
        if ($remainder !== '' && rtrim($remainder, '0') !== '') {
            $totalMs = bcadd($totalMs, '1', 0);
        }

        return $totalMs;
    }

    /**
     * @param  numeric-string  $costAmount30_8
     * @return numeric-string
     */
    private function convertToCreditsMinor(
        RateCardEntry $e,
        CreditPolicy $p,
        ?NormalizedUsage $u,
        string $costAmount30_8,
    ): string {
        if ($p->creditScale < 0 || $p->creditScale > 6) {
            throw new InvalidArgumentException("Invalid credit_scale: {$p->creditScale}");
        }

        $scaleFactor = bcpow('10', (string) $p->creditScale, 0);
        // Точное целочисленное представление в 10^-8 валюты (сохраняет суб-микро 0.00000001 без потерь!)
        $costNano100 = bcmul($costAmount30_8, '100000000', 0);

        return match ($p->conversionMode) {
            ConversionMode::ReferenceModelAnchor => $this->convertByReferenceAnchor($p, $costNano100, $scaleFactor),
            ConversionMode::CostMultiplier => $this->convertByCostMultiplier($p, $costNano100, $scaleFactor),
            ConversionMode::ExplicitPerModelWeights => $this->computeExplicitWeightCredits(
                $e,
                $p,
                $u ?? throw new InvalidArgumentException('NormalizedUsage is required for explicit_per_model_weights.'),
            ),
        };
    }

    /**
     * @param  numeric-string  $costNano100
     * @param  numeric-string  $scaleFactor
     * @return numeric-string
     */
    private function convertByReferenceAnchor(CreditPolicy $p, string $costNano100, string $scaleFactor): string
    {
        if ($p->referenceCostMicrosPerCredit === null || $p->referenceCostMicrosPerCredit < 1) {
            throw new InvalidArgumentException('reference_cost_micros_per_credit must be >= 1.');
        }
        if ($p->marginBps === null || $p->marginBps < 10_000) {
            throw new InvalidArgumentException('margin_bps must be >= 10000.');
        }

        // costAmount * 10^8 * marginBps * 10^scale / (referenceCostMicrosPerCredit * 100 * 10000)
        $numerator = bcmul(bcmul($costNano100, (string) $p->marginBps, 0), $scaleFactor, 0);
        $denominator = bcmul((string) $p->referenceCostMicrosPerCredit, '1000000', 0);

        return self::ceilDiv($numerator, $denominator);
    }

    /**
     * @param  numeric-string  $costNano100
     * @param  numeric-string  $scaleFactor
     * @return numeric-string
     */
    private function convertByCostMultiplier(CreditPolicy $p, string $costNano100, string $scaleFactor): string
    {
        if ($p->creditPriceMicros === null || $p->markupBps === null) {
            throw new InvalidArgumentException('credit_price_micros and markup_bps are required for cost_multiplier.');
        }

        return $this->convertByCostMultiplierParams($p->creditPriceMicros, $p->markupBps, $costNano100, $scaleFactor);
    }

    /**
     * Зафиксированная формула markupBps (0..100_000, A2 #5):
     *   multiplier = (10000 + markupBps) / 10000
     *   0 => 1.0000x, 1 => 1.0001x, 10000 => 2.0000x.
     *
     * @param  numeric-string  $costNano100
     * @param  numeric-string  $scaleFactor
     * @return numeric-string
     */
    private function convertByCostMultiplierParams(
        int $creditPriceMicros,
        int $markupBps,
        string $costNano100,
        string $scaleFactor,
    ): string {
        if ($creditPriceMicros < 1) {
            throw new InvalidArgumentException('credit_price_micros must be >= 1.');
        }
        if ($markupBps < 0 || $markupBps > 100_000) {
            throw new InvalidArgumentException("markup_bps must be within [0, 100000], got: {$markupBps}");
        }

        $multiplierBps = bcadd('10000', (string) $markupBps, 0);
        $numerator = bcmul(bcmul($costNano100, $multiplierBps, 0), $scaleFactor, 0);
        $denominator = bcmul((string) $creditPriceMicros, '1000000', 0);

        return self::ceilDiv($numerator, $denominator);
    }

    /** @return numeric-string */
    private function computeExplicitWeightCredits(RateCardEntry $e, CreditPolicy $p, NormalizedUsage $u): string
    {
        $w = $p->explicitWeights;
        if (! is_array($w)) {
            throw new InvalidArgumentException('Missing explicit_weights for explicit_per_model_weights mode.');
        }

        foreach (self::REQUIRED_EXPLICIT_WEIGHT_KEYS as $requiredKey) {
            if (! array_key_exists($requiredKey, $w) || ! is_int($w[$requiredKey]) || $w[$requiredKey] < 0) {
                throw new InvalidArgumentException("Missing or invalid explicit_weights.{$requiredKey}.");
            }
        }

        $effectiveOutput = (string) $u->outputTokens;
        $effectiveReasoning = (string) $u->reasoningTokens;
        if ($e->thinkingIncludedInOutput) {
            $effectiveOutput = bcadd($effectiveOutput, $effectiveReasoning, 0);
            $effectiveReasoning = '0';
        }

        $tokenNum = '0';
        $tokenNum = bcadd($tokenNum, bcmul((string) $u->uncachedInputTokens, (string) $w['input_per_million_minor'], 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul((string) $u->cachedInputTokens, (string) $w['cached_input_per_million_minor'], 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul((string) $u->cacheWriteTokens, (string) $w['cache_write_per_million_minor'], 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul($effectiveOutput, (string) $w['output_per_million_minor'], 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul($effectiveReasoning, (string) $w['reasoning_per_million_minor'], 0), 0);
        $tokenNum = bcadd($tokenNum, bcmul((string) $u->embeddingTokens, (string) $w['embedding_per_million_minor'], 0), 0);
        $tokenCredits = self::ceilDiv($tokenNum, '1000000');

        $audioInCredits = self::ceilDiv(bcmul((string) $u->audioInputMs, (string) $w['audio_input_per_minute_minor'], 0), '60000');
        $audioOutCredits = self::ceilDiv(bcmul((string) $u->audioOutputMs, (string) $w['audio_output_per_minute_minor'], 0), '60000');

        $unitCredits = '0';
        $unitCredits = bcadd($unitCredits, bcmul((string) $u->imageUnits, (string) $w['per_image_minor'], 0), 0);
        $unitCredits = bcadd($unitCredits, bcmul((string) $u->ocrPages, (string) $w['per_ocr_page_minor'], 0), 0);
        $unitCredits = bcadd($unitCredits, bcmul((string) $u->cacheStorageTokenHours, (string) $w['storage_per_token_hour_minor'], 0), 0);
        $unitCredits = bcadd($unitCredits, (string) $w['fixed_call_minor'], 0);
        $unitCredits = bcadd($unitCredits, (string) $w['cache_create_minor'], 0);

        return bcadd(bcadd($tokenCredits, bcadd($audioInCredits, $audioOutCredits, 0), 0), $unitCredits, 0);
    }

    /**
     * @param  numeric-string  $numerator
     * @param  numeric-string  $denominator
     * @return numeric-string
     */
    public static function ceilDiv(string $numerator, string $denominator): string
    {
        if (preg_match(self::NUMERIC_INT_PATTERN, $numerator) !== 1) {
            throw new InvalidArgumentException("Numerator must be a non-negative integer string: {$numerator}");
        }
        if (preg_match(self::NUMERIC_INT_PATTERN, $denominator) !== 1 || bccomp($denominator, '0', 0) <= 0) {
            throw new InvalidArgumentException("Denominator must be a positive integer string: {$denominator}");
        }
        if (bccomp($numerator, '0', 0) === 0) {
            return '0';
        }

        return bcdiv(bcadd($numerator, bcsub($denominator, '1', 0), 0), $denominator, 0);
    }
}

/**
 * Эталон P2.2 (Canonical v5.0: A2 #6, A3 #5, A4 #5): OutputClampingCalculator — вычисляет доказанную совместную
 * верхнюю границу (maxOutputTokens + maxReasoningTokens) поверх ВСЕХ оплачиваемых модальностей
 * под провайдерским прайсом И активной кредитной политикой!
 *
 * Канонические свойства UpperBoundRequest (1:1 в Spec 03, P2.2 и здесь):
 *   inputTokensUpper, cachedInputTokensUpper, cacheWriteTokensUpper,
 *   requestedMaxOutputTokens, requestedMaxReasoningTokens, requestedCombinedCap (?int),
 *   audioInputMsUpper, audioOutputMsUpper, imageUnitsUpper,
 *   embeddingTokensUpper, ocrPagesUpper, cacheStorageTokenHoursUpper,
 *   safetyMarginBps (1..10000), inputTokenizerOverheadBps (10000..15000),
 *   hardStop (bool), capabilities (ModelCapabilities), provenModalities (list<string>).
 *
 * При thinkingIncludedInOutput === true жёстко соблюдается:
 *   $effectiveCombinedCap = min($request->requestedCombinedCap ?? $capabilities->hardMaxOutputTokens, $capabilities->hardMaxOutputTokens);
 *   targetVisible <= min($request->requestedMaxOutputTokens, $effectiveCombinedCap);
 *   targetReasoning <= min($request->requestedMaxReasoningTokens, $effectiveCombinedCap);
 *   targetVisible + targetReasoning <= $effectiveCombinedCap!
 */
final class OutputClampingCalculator
{
    private const string NUMERIC_INT_PATTERN = '/^[0-9]{1,38}$/D';

    /** @var list<string> Фиксированные / входные модальности, проверяемые на доказанность границы */
    private const array FIXED_MODALITIES = [
        'uncached_input',
        'cached_input',
        'cache_write',
        'embedding',
        'audio_input',
        'audio_output',
        'image',
        'ocr',
        'cache_storage',
    ];

    public function __construct(private readonly DualValuationCalculator $calculator) {}

    /**
     * Единственная каноническая сигнатура во всей программе (Spec 03, Spec 07, P2.2, P6.3):
     *   clamp(RateCardSnapshot, CreditPolicy, UpperBoundRequest, string $availableCreditsMinor): ClampingPlan
     *
     * @param  numeric-string  $availableCreditsMinor
     */
    public function clamp(
        RateCardSnapshot $card,
        CreditPolicy $policy,
        UpperBoundRequest $request,
        string $availableCreditsMinor,
    ): ClampingPlan {
        if (preg_match(self::NUMERIC_INT_PATTERN, $availableCreditsMinor) !== 1) {
            throw new InvalidArgumentException("Invalid availableCreditsMinor: {$availableCreditsMinor}");
        }
        if ($request->inputTokenizerOverheadBps < 10_000 || $request->inputTokenizerOverheadBps > 15_000) {
            throw new InvalidArgumentException(
                "inputTokenizerOverheadBps must be within [10000, 15000]: {$request->inputTokenizerOverheadBps}"
            );
        }
        if ($request->safetyMarginBps < 1 || $request->safetyMarginBps > 10_000) {
            throw new InvalidArgumentException(
                "safetyMarginBps must be within [1, 10000]: {$request->safetyMarginBps}"
            );
        }

        $capabilities = $request->capabilities;
        if (
            $request->requestedMaxOutputTokens < 0
            || $request->requestedMaxReasoningTokens < 0
            || ($request->requestedCombinedCap !== null && $request->requestedCombinedCap < 0)
            || $capabilities->hardMaxOutputTokens < 0
            || $capabilities->hardMaxReasoningTokens < 0
        ) {
            throw new InvalidArgumentException('Token caps must be >= 0.');
        }

        $entry = $card->entry;

        // 1. Fail-closed проверка КАЖДОЙ оплачиваемой модальности (под провайдером И под CreditPolicy!)
        if ($request->hardStop) {
            foreach (self::FIXED_MODALITIES as $modality) {
                if (self::isModalityPaid($modality, $entry, $policy) && ! $request->hasProvenBound($modality)) {
                    throw new UnprovableUpperBoundException("unprovable_modality_bound:{$modality}");
                }
            }

            if (
                self::isModalityPaid('output', $entry, $policy)
                && (! $entry->supportsMaxOutputTokens || ! $capabilities->supportsMaxOutputTokens)
            ) {
                return new ClampingPlan(
                    admitted: false,
                    maxOutputTokens: 0,
                    maxReasoningTokens: 0,
                    estimatedCreditsMinor: '0',
                    reason: 'unclampable_output_under_hard_stop',
                );
            }

            $reasoningPaid = self::isModalityPaid('reasoning', $entry, $policy);
            if (
                $reasoningPaid
                && ! $entry->thinkingIncludedInOutput
                && (! $entry->supportsMaxReasoningTokens || ! $capabilities->supportsMaxReasoningTokens)
            ) {
                return new ClampingPlan(
                    admitted: false,
                    maxOutputTokens: 0,
                    maxReasoningTokens: 0,
                    estimatedCreditsMinor: '0',
                    reason: 'unclampable_reasoning_under_hard_stop',
                );
            }
            if (
                $reasoningPaid
                && $entry->thinkingIncludedInOutput
                && (! $entry->supportsMaxOutputTokens || ! $capabilities->supportsMaxOutputTokens)
            ) {
                return new ClampingPlan(
                    admitted: false,
                    maxOutputTokens: 0,
                    maxReasoningTokens: 0,
                    estimatedCreditsMinor: '0',
                    reason: 'unclampable_joint_output_reasoning_under_hard_stop',
                );
            }
        }

        // 2. Входные и фиксированные модальности с запасом СВЕРХУ на погрешность токенизатора
        $safeUncachedInput = self::scaleUpInt($request->inputTokensUpper, $request->inputTokenizerOverheadBps);
        $safeCachedInput = self::scaleUpInt($request->cachedInputTokensUpper, $request->inputTokenizerOverheadBps);
        $safeCacheWrite = self::scaleUpInt($request->cacheWriteTokensUpper, $request->inputTokenizerOverheadBps);

        $baselineUsage = new NormalizedUsage(
            uncachedInputTokens: $safeUncachedInput,
            cachedInputTokens: $safeCachedInput,
            cacheWriteTokens: $safeCacheWrite,
            outputTokens: 0,
            reasoningTokens: 0,
            audioInputMs: $request->audioInputMsUpper,
            audioOutputMs: $request->audioOutputMsUpper,
            imageUnits: $request->imageUnitsUpper,
            embeddingTokens: $request->embeddingTokensUpper,
            ocrPages: $request->ocrPagesUpper,
            cacheStorageTokenHours: $request->cacheStorageTokenHoursUpper,
        );
        $baselineValuation = $this->calculator->evaluate($card, $policy, $baselineUsage);
        $this->calculator->assertPreFlightBounds($baselineValuation);
        $baselineCredits = (string) $baselineValuation->billableCreditsMinor;

        if (bccomp($availableCreditsMinor, $baselineCredits, 0) < 0) {
            return new ClampingPlan(
                admitted: false,
                maxOutputTokens: 0,
                maxReasoningTokens: 0,
                estimatedCreditsMinor: $baselineCredits,
                reason: 'insufficient_credits_for_input',
            );
        }

        $surplus = bcsub($availableCreditsMinor, $baselineCredits, 0);
        $allowedExtra = bcdiv(bcmul($surplus, (string) $request->safetyMarginBps, 0), '10000', 0);
        $budgetCeiling = bcadd($baselineCredits, $allowedExtra, 0);

        // 3. При thinkingIncludedInOutput === true жёстко соблюдаем эффективный совместный cap (A3 #5):
        //    $effectiveCombinedCap = min($request->requestedCombinedCap ?? $capabilities->hardMaxOutputTokens, $capabilities->hardMaxOutputTokens)
        //    targetVisible <= min(requestedMaxOutputTokens, $effectiveCombinedCap)
        //    targetReasoning <= min(requestedMaxReasoningTokens, $effectiveCombinedCap)
        //    targetVisible + targetReasoning <= $effectiveCombinedCap!
        if ($entry->thinkingIncludedInOutput) {
            $effectiveCombinedCap = min(
                $request->requestedCombinedCap ?? $capabilities->hardMaxOutputTokens,
                $capabilities->hardMaxOutputTokens,
            );
            $targetOut = min($request->requestedMaxOutputTokens, $effectiveCombinedCap);
            $targetReason = min($request->requestedMaxReasoningTokens, $effectiveCombinedCap);
            if (($targetOut + $targetReason) > $effectiveCombinedCap) {
                [$targetOut, $targetReason] = self::partitionJointTokens(
                    $effectiveCombinedCap,
                    $targetOut,
                    $targetReason,
                );
            }
        } else {
            $targetOut = min($request->requestedMaxOutputTokens, $capabilities->hardMaxOutputTokens);
            $targetReason = ($entry->supportsMaxReasoningTokens && $capabilities->supportsMaxReasoningTokens)
                ? min($request->requestedMaxReasoningTokens, $capabilities->hardMaxReasoningTokens)
                : 0;
        }

        $totalTarget = $targetOut + $targetReason;
        $low = 0;
        $high = $totalTarget;

        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            [$probeOut, $probeReason] = self::partitionJointTokens($mid, $targetOut, $targetReason);

            $probe = new NormalizedUsage(
                uncachedInputTokens: $safeUncachedInput,
                cachedInputTokens: $safeCachedInput,
                cacheWriteTokens: $safeCacheWrite,
                outputTokens: $probeOut,
                reasoningTokens: $probeReason,
                audioInputMs: $request->audioInputMsUpper,
                audioOutputMs: $request->audioOutputMsUpper,
                imageUnits: $request->imageUnitsUpper,
                embeddingTokens: $request->embeddingTokensUpper,
                ocrPages: $request->ocrPagesUpper,
                cacheStorageTokenHours: $request->cacheStorageTokenHoursUpper,
            );
            $probeValuation = $this->calculator->evaluate($card, $policy, $probe);
            $probeCredits = (string) $probeValuation->billableCreditsMinor;

            $withinCap = bccomp($probeValuation->providerCostMicros, DualValuationCalculator::MAX_PREFLIGHT_PROVIDER_COST_MICROS, 0) <= 0
                && bccomp($probeCredits, DualValuationCalculator::MAX_PREFLIGHT_CREDITS_MINOR, 0) <= 0;

            if ($withinCap && bccomp($probeCredits, $budgetCeiling, 0) <= 0) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        [$finalOut, $finalReason] = self::partitionJointTokens($low, $targetOut, $targetReason);

        if ($finalOut === 0 && $request->requestedMaxOutputTokens > 0 && $request->hardStop) {
            return new ClampingPlan(
                admitted: false,
                maxOutputTokens: 0,
                maxReasoningTokens: 0,
                estimatedCreditsMinor: $baselineCredits,
                reason: 'insufficient_credits_for_output',
            );
        }

        $finalUsage = new NormalizedUsage(
            uncachedInputTokens: $safeUncachedInput,
            cachedInputTokens: $safeCachedInput,
            cacheWriteTokens: $safeCacheWrite,
            outputTokens: $finalOut,
            reasoningTokens: $finalReason,
            audioInputMs: $request->audioInputMsUpper,
            audioOutputMs: $request->audioOutputMsUpper,
            imageUnits: $request->imageUnitsUpper,
            embeddingTokens: $request->embeddingTokensUpper,
            ocrPages: $request->ocrPagesUpper,
            cacheStorageTokenHours: $request->cacheStorageTokenHoursUpper,
        );
        $finalValuation = $this->calculator->evaluate($card, $policy, $finalUsage);
        $this->calculator->assertPreFlightBounds($finalValuation);
        $estimatedCreditsMinor = (string) $finalValuation->billableCreditsMinor;
        $clamped = $finalOut < $request->requestedMaxOutputTokens || $finalReason < $request->requestedMaxReasoningTokens;

        return new ClampingPlan(
            admitted: true,
            maxOutputTokens: $finalOut,
            maxReasoningTokens: $finalReason,
            estimatedCreditsMinor: $estimatedCreditsMinor,
            reason: $clamped ? 'clamped_to_remaining_credits' : 'within_budget',
        );
    }

    /**
     * Проверяет платность модальности по ОБОИМ источникам:
     * (а) провайдерской rate-карте (для metered_api), И
     * (б) активной CreditPolicy (`explicit_per_model_weights` может тарифицировать reasoning/image даже при provider rate = 0!).
     */
    private static function isModalityPaid(string $modality, RateCardEntry $entry, CreditPolicy $policy): bool
    {
        $providerRate = 0;
        if ($entry->billingMode === BillingMode::MeteredApi) {
            $providerRate = match ($modality) {
                'uncached_input' => $entry->inputPerMillionMicros,
                'cached_input' => $entry->cachedInputPerMillionMicros ?? $entry->inputPerMillionMicros,
                'cache_write' => $entry->cacheWritePerMillionMicros ?? $entry->inputPerMillionMicros,
                'output' => $entry->outputPerMillionMicros,
                'reasoning' => $entry->thinkingIncludedInOutput
                    ? $entry->outputPerMillionMicros
                    : $entry->reasoningPerMillionMicros,
                'embedding' => $entry->embeddingPerMillionMicros,
                'audio_input' => $entry->audioInputPerMinuteMicros,
                'audio_output' => $entry->audioOutputPerMinuteMicros,
                'image' => $entry->perImageMicros,
                'ocr' => $entry->perOcrPageMicros,
                'cache_storage' => $entry->storagePerTokenHourMicros,
                default => 0,
            };
        }

        if ($providerRate > 0) {
            return true;
        }

        if ($policy->conversionMode !== ConversionMode::ExplicitPerModelWeights || ! is_array($policy->explicitWeights)) {
            return false;
        }

        $w = $policy->explicitWeights;
        $explicitRate = match ($modality) {
            'uncached_input' => $w['input_per_million_minor'] ?? 0,
            'cached_input' => $w['cached_input_per_million_minor'] ?? 0,
            'cache_write' => $w['cache_write_per_million_minor'] ?? 0,
            'output' => $w['output_per_million_minor'] ?? 0,
            'reasoning' => $entry->thinkingIncludedInOutput
                ? ($w['output_per_million_minor'] ?? 0)
                : ($w['reasoning_per_million_minor'] ?? 0),
            'embedding' => $w['embedding_per_million_minor'] ?? 0,
            'audio_input' => $w['audio_input_per_minute_minor'] ?? 0,
            'audio_output' => $w['audio_output_per_minute_minor'] ?? 0,
            'image' => $w['per_image_minor'] ?? 0,
            'ocr' => $w['per_ocr_page_minor'] ?? 0,
            'cache_storage' => $w['storage_per_token_hour_minor'] ?? 0,
            default => 0,
        };

        return $explicitRate > 0;
    }

    private static function scaleUpInt(int $value, int $bps): int
    {
        if ($value < 0) {
            throw new InvalidArgumentException('Token count cannot be negative.');
        }
        $scaled = DualValuationCalculator::ceilDiv(bcmul((string) $value, (string) $bps, 0), '10000');
        if (bccomp($scaled, (string) PHP_INT_MAX, 0) > 0) {
            throw new InvalidArgumentException('Scaled token bound exceeds PHP_INT_MAX.');
        }

        return (int) $scaled;
    }

    /** @return array{0: int, 1: int} */
    private static function partitionJointTokens(int $budgetTokens, int $targetOut, int $targetReason): array
    {
        $totalTarget = $targetOut + $targetReason;
        if ($totalTarget === 0 || $budgetTokens === 0) {
            return [0, 0];
        }
        if ($budgetTokens >= $totalTarget) {
            return [$targetOut, $targetReason];
        }
        if ($targetReason === 0) {
            return [$budgetTokens, 0];
        }

        $out = (int) bcdiv(bcmul((string) $budgetTokens, (string) $targetOut, 0), (string) $totalTarget, 0);
        $reason = min($targetReason, $budgetTokens - $out);
        $out = min($targetOut, $budgetTokens - $reason);

        return [$out, $reason];
    }
}

/**
 * Эталон паритета `AgentHubReceiptPolicy` Agelto (A2 #20):
 * - точный набор `AsyncOperationAck::TERMINAL` (регистронезависимая проверка + требование UPPERCASE + `!== 'UNKNOWN_OUTCOME'`),
 * - при `cost_confirmed === true` и неверном `result_sha256` возвращает `ReceiptOutcome::BilledError`
 *   с СОХРАНЕНИЕМ `confirmedAmount` (matching AgentHubReceiptPolicy.php:72-74!),
 * - явное сохранение `usage = null` без подстановки фиктивных счётчиков.
 */
final class AgentHubReceiptParityReference
{
    /** @var list<string> Точный список из Agelto App\Dto\Llm\AgentHub\AsyncOperationAck::TERMINAL */
    public const array TERMINAL_STATUSES = [
        'completed',
        'failed',
        'validation_failed',
        'cancelled',
        'unknown_outcome',
    ];

    /**
     * @return array{outcome: string, confirmed_amount: ?string, reason: string, usage_verified: bool, usage: ?array<string, int|bool>}
     */
    public static function assess(string $purpose, int $httpStatus, string $rawBody): array
    {
        $unknown = [
            'outcome' => 'unknown',
            'confirmed_amount' => null,
            'reason' => 'agenthub/1:charge_unproven',
            'usage_verified' => false,
            'usage' => null,
        ];

        if ($purpose !== 'generate') {
            return $unknown;
        }

        if (self::isSubmitRejection($httpStatus, $rawBody)) {
            return [
                'outcome' => 'billed_error',
                'confirmed_amount' => '0.00000000',
                'reason' => 'agenthub/1:submit_rejected',
                'usage_verified' => false,
                'usage' => null,
            ];
        }

        $value = json_decode($rawBody, true);
        if (! is_array($value)) {
            return $unknown;
        }

        $receipt = is_string($value['receipt'] ?? null) ? json_decode($value['receipt'], true) : null;
        if (! is_array($receipt)) {
            return $unknown;
        }

        $status = $receipt['status'] ?? null;
        if (
            $httpStatus !== 200
            || ! is_string($status)
            || ! in_array(strtolower($status), self::TERMINAL_STATUSES, true)
            || $status !== strtoupper($status)
            || $status === 'UNKNOWN_OUTCOME'
            || ($receipt['cost_confirmed'] ?? null) !== true
            || ($value['failover_policy'] ?? null) !== 'none'
        ) {
            return $unknown;
        }

        $rawTotal = $receipt['total_cost_usd'] ?? null;
        // 1:1 паритет с реальным Agelto FinancialAmount.php:15 (макс. 16 целых цифр, НЕ 22! A3 #12)
        if (! is_string($rawTotal) || preg_match('/^[0-9]{1,16}(?:\.[0-9]{1,8})?$/D', $rawTotal) !== 1) {
            return $unknown;
        }
        $cost = bcadd($rawTotal, '0', 8);

        $attempts = $receipt['attempts'] ?? null;
        if (! is_array($attempts) || ! array_is_list($attempts)) {
            return $unknown;
        }

        $sum = '0.00000000';
        $seen = [];
        foreach ($attempts as $attempt) {
            if (! is_array($attempt)) {
                return $unknown;
            }
            $id = $attempt['attempt_id'] ?? null;
            $attemptCost = $attempt['cost_usd'] ?? null;
            if (
                ! is_string($id)
                || isset($seen[$id])
                || ($attempt['account_id'] ?? null) !== ($receipt['actual_account_id'] ?? null)
                || ! is_string($attemptCost)
                || preg_match('/^[0-9]{1,16}(?:\.[0-9]{1,8})?$/D', $attemptCost) !== 1
                || ($attempt['status'] ?? null) === 'UNKNOWN_OUTCOME'
            ) {
                return $unknown;
            }
            $seen[$id] = true;
            $sum = bcadd($sum, bcadd($attemptCost, '0', 8), 8);
        }

        $mode = $receipt['billing_mode'] ?? null;
        if (
            bccomp($sum, $cost, 8) !== 0
            || ! in_array($mode, ['subscription_quota', 'metered_api'], true)
            || ($mode === 'metered_api' && $attempts === [] && ! in_array($status, ['FAILED', 'CANCELLED'], true))
            || ($mode === 'subscription_quota' && bccomp($cost, '0.00000000', 8) !== 0)
        ) {
            return $unknown;
        }

        $result = $value['result'] ?? null;
        // Паритет с AgentHubReceiptPolicy.php:72-74: при cost_confirmed=true неверный result_sha256
        // возвращает BilledError с сохранением подтверждённой стоимости $cost!
        $outcome = (
            $status === 'COMPLETED'
            && is_string($result)
            && hash('sha256', $result) === ($receipt['result_sha256'] ?? null)
        ) ? 'success' : 'billed_error';

        $parsedUsage = self::parseUsage($receipt['usage'] ?? null);

        return [
            'outcome' => $outcome,
            'confirmed_amount' => $cost,
            'reason' => 'agenthub/1:'.$mode,
            'usage_verified' => $parsedUsage !== null,
            'usage' => $parsedUsage,
        ];
    }

    private static function isSubmitRejection(int $httpStatus, string $rawBody): bool
    {
        if ($httpStatus < 400 || $httpStatus >= 500 || in_array($httpStatus, [408, 409, 425, 429], true)) {
            return false;
        }
        $payload = json_decode($rawBody, true);
        $error = is_array($payload) ? ($payload['error'] ?? null) : null;
        $code = is_array($error) ? ($error['code'] ?? null) : null;

        return is_string($code) && $code !== '';
    }

    /** @return ?array<string, int|bool> */
    private static function parseUsage(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }
        $tokens = [];
        foreach (['input_tokens', 'cached_read_tokens', 'output_tokens', 'reasoning_tokens'] as $key) {
            $count = $value[$key] ?? null;
            if (! is_int($count) || $count < 0 || $count > 1_000_000_000) {
                return null;
            }
            $tokens[] = $count;
        }
        [$input, $cached, $output, $reasoning] = $tokens;

        return [
            'uncached_input_tokens' => max(0, $input - $cached),
            'cached_input_tokens' => $cached,
            'cache_write_tokens' => 0,
            'output_tokens' => max(0, $output - $reasoning),
            'reasoning_tokens' => $reasoning,
            'audio_input_ms' => 0,
            'audio_output_ms' => 0,
            'image_units' => 0,
            'embedding_tokens' => 0,
            'ocr_pages' => 0,
            'cache_storage_token_hours' => 0,
            'unknown' => false,
        ];
    }
}
