<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Tax;

use Billing\Domain\Tax\RussianTaxCalculator;
use Billing\Domain\Tax\TaxComputationInput;
use Billing\Domain\Tax\TaxPolicyVersion;
use Billing\Infrastructure\Billium\Documents\DocumentRenderBindingStore;
use Billium\Documents\Contracts\DocumentTaxArithmetic;
use Billium\Documents\Contracts\DocumentTaxSnapshotPort;
use Billium\Documents\Data\DocumentTaxLineSnapshot;
use Billium\Documents\Data\DocumentTaxSnapshot;
use Billium\Documents\Data\TaxArithmeticLineInput;
use Billium\Documents\Data\TaxSnapshotRequest;
use Billium\Documents\Enums\TaxConvention;
use DateTimeImmutable;
use DomainException;

final readonly class EdufyDocumentTaxSnapshotAdapter implements DocumentTaxSnapshotPort
{
    public function __construct(
        private RussianTaxCalculator $calculator,
        private DocumentTaxArithmetic $arithmetic,
        private DocumentRenderBindingStore $documents,
    ) {}

    public function resolve(TaxSnapshotRequest $request): DocumentTaxSnapshot
    {
        EdufyRatingTaxSnapshotAdapter::assertOutsideTransaction();
        if ($request->currency !== 'RUB' || $request->currencyExponent !== 2 || $request->jurisdictionRef !== 'RU') {
            throw new DomainException('Russian document tax policy requires RUB with scale 2 and jurisdiction RU');
        }

        $frozen = $request->sellerSnapshot;
        $point = $frozen['taxPoint'] ?? $frozen['tax_point'] ?? $this->documents->taxPoint($request);
        if (! is_string($point) || ! preg_match('/\A\d{4}-\d{2}-\d{2}(?:[T ].*)?\z/', $point)) {
            throw new DomainException('Frozen document tax point is required');
        }
        $taxPoint = new DateTimeImmutable($point);
        $lines = $rules = $noTaxReasons = $evidence = [];
        foreach ($request->lines as $line) {
            $category = TaxComputationInput::categoryForComponent($line->componentRef);
            $rule = $this->calculator->resolveRule(EdufyRatingTaxSnapshotAdapter::sellerInput(
                $request->sellerRef, $taxPoint, $category, $frozen,
            ));
            if ($request->convention === TaxConvention::NoneDeclared && $rule->noTaxReason === null) {
                throw new InvalidDocumentDraftConventionException('NoneDeclared requires an exempt tax rule on every line');
            }
            if ($rule->noTaxReason !== null) {
                $noTaxReasons[$rule->noTaxReason] = $rule->noTaxReason;
            }
            $rules[$line->lineRef] = $rule;
            $evidence[$line->lineRef] = $rule->evidence();
            $lines[] = new TaxArithmeticLineInput(
                $line->lineRef, bcdiv(bcadd((string) $line->netMinor, (string) $line->discountMinor, 0), '100', 2),
                bcdiv((string) $line->discountMinor, '100', 2), $rule->rateDecimal(), $rule->taxCode,
            );
        }
        $noTaxReason = $request->convention === TaxConvention::NoneDeclared ? implode(' / ', $noTaxReasons) : null;
        $totals = $this->arithmetic->calculate($lines, $request->convention, $request->currency, $request->roundingMode,
            $request->discountTaxOrder, $noTaxReason);
        $snapshots = [];
        foreach ($totals->lines as $line) {
            $rule = $rules[$line->lineRef];
            $snapshots[] = new DocumentTaxLineSnapshot($line->lineRef, $rule->taxCode, $rule->rateDecimal(),
                $line->netMinor, $line->taxMinor, $line->grossMinor);
        }
        ksort($evidence);
        $version = TaxPolicyVersion::at($taxPoint)->value;
        $digest = hash('sha256', json_encode([$request->inputDigest, $request->basisDigest,
            $taxPoint->format(DATE_ATOM), $evidence], JSON_THROW_ON_ERROR));

        return new DocumentTaxSnapshot(
            'tax:document:'.$digest, $version, $taxPoint->format(DATE_ATOM), $request->convention, $totals->currency,
            $totals->currencyExponent, $totals->subtotalMinor, $totals->taxMinor, $totals->totalMinor, $snapshots,
            $request->inputDigest, $digest, 'edufy.ru_tax_policy', $version, $noTaxReason,
        );
    }
}

final class InvalidDocumentDraftConventionException extends DomainException {}
