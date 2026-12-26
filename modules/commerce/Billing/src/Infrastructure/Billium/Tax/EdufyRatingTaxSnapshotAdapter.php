<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Billium\Tax;

use Billing\Domain\Models\LegalEntity;
use Billing\Domain\Tax\RussianTaxCalculator;
use Billing\Domain\Tax\TaxComputationInput;
use Billium\Core\Contracts\Runtime\CallerContext;
use Billium\Rating\Contracts\TaxSnapshotPort;
use Billium\Rating\Data\Tax\TaxCorrectionPolicySnapshot;
use Billium\Rating\Data\Tax\TaxCorrectionRequest;
use Billium\Rating\Data\Tax\TaxResolutionRequest;
use Billium\Rating\Data\Tax\TaxSnapshot;
use Billium\Rating\Enums\TaxMode;
use Billium\Rating\Enums\TaxSnapshotKind;
use Billium\Rating\Internal\Adapters\ScheduleOccurrenceAdapter;
use Billium\Rating\Internal\Canonical\CanonicalJson;
use Billium\Rating\Internal\Storage\RatingStore;
use Closure;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class EdufyRatingTaxSnapshotAdapter implements TaxSnapshotPort
{
    /** @param (Closure(string, DateTimeImmutable, string): TaxComputationInput)|null $sellerProfile */
    public function __construct(
        private RussianTaxCalculator $calculator,
        private RatingComponentTaxCategoryRepository $componentCategories,
        private OriginalTaxSnapshotRepository $originalSnapshots,
        private ?Closure $sellerProfile = null,
    ) {}

    public function resolve(TaxResolutionRequest $request): TaxSnapshot
    {
        self::assertOutsideTransaction();
        if ($request->currency !== 'RUB' || ! in_array($request->jurisdictionHint, ['', 'RU'], true)) {
            throw new DomainException('Russian tax policy requires RUB and jurisdiction RU');
        }

        $category = $this->componentCategories->categoryForComponent($request->componentRef);
        $profile = $this->sellerProfile ?? self::sellerInput(...);
        $rule = $this->calculator->resolveRule($profile($request->sellerRef, $request->taxPoint, $category));
        $evidence = CanonicalJson::digest([$request->sellerRef, $request->environment, $request->componentRef,
            $request->taxPoint, $rule->evidence()]);

        return new TaxSnapshot(
            'tax:rating:'.CanonicalJson::digest([$request->inputDigest, $evidence]),
            TaxSnapshotKind::Standard, $rule->noTaxReason === null ? TaxMode::Exclusive : TaxMode::NoneDeclared,
            'RU', $rule->taxCode, $rule->rateDecimal(), new DateTimeImmutable($rule->effectiveFrom.'T00:00:00Z'),
            $request->taxPoint, $rule->noTaxReason, 'edufy.ru_tax_policy', $rule->version->value, $request->inputDigest, $evidence,
        );
    }

    public function resolveCorrection(TaxCorrectionRequest $request): TaxCorrectionPolicySnapshot
    {
        self::assertOutsideTransaction();
        [$original, $category] = $this->originalSnapshots->findAndVerify($request);
        if ($original->snapshotRef !== $request->originalTaxSnapshotRef
            || ! hash_equals(CanonicalJson::digest($original), $request->originalTaxSnapshotDigest)) {
            throw new DomainException('Original tax snapshot digest mismatch');
        }
        $evidence = CanonicalJson::digest([$original->evidenceDigest, $request->originalTaxSnapshotDigest, $category]);
        $selected = new TaxSnapshot(
            'tax:correction:'.CanonicalJson::digest([$request->inputDigest, $evidence]),
            TaxSnapshotKind::Correction, $original->mode, $original->jurisdiction, $original->taxCode, $original->rate,
            $original->effectiveDate, $original->taxPoint, $original->noTaxReason, $original->resolver,
            $original->resolverVersion, $request->inputDigest, $evidence,
        );

        return new TaxCorrectionPolicySnapshot(
            'edufy.ru_tax_correction.original_tax_point', $original->resolverVersion, 'original_rate',
            $selected, $original->effectiveDate, null, $request->inputDigest,
            CanonicalJson::digest($selected), $original->resolverVersion,
        );
    }

    public static function assertOutsideTransaction(): void
    {
        if (DB::connection()->transactionLevel() !== 0 || DB::connection(config('billium.connection'))->transactionLevel() !== 0) {
            throw new LogicException('Billium tax resolution requires SQL transaction level zero');
        }
    }

    /** @param array<string, mixed> $frozenProfile */
    public static function sellerInput(string $seller, DateTimeImmutable $point, string $category, array $frozenProfile = []): TaxComputationInput
    {
        $regime = $frozenProfile['taxRegime'] ?? $frozenProfile['tax_regime'] ?? null;
        if ($regime === null) {
            $parts = explode(':', $seller);
            $type = $parts[1] ?? '';
            $id = $parts[2] ?? null;
            if ($seller === 'seller:edufy_platform') {
                $type = 'platform_seller';
            }
            $query = LegalEntity::query()->where('owner_type', $type)->whereIn('status', ['verified', 'active_individual']);
            $entity = $query->when($id !== null, static fn ($q) => $q->where('owner_id', $id))->sole();
            $regime = $entity->tax_regime->value;
            $frozenProfile['verifiedVatEvidence'] = config('edufy-billing-host.tax.verified_seller_evidence.'.$seller, []);
            if ($entity->status->value === 'verified' && $entity->edu_license_issued_at !== null
                && $entity->edu_license_issued_at->format('Y-m-d') <= $point->format('Y-m-d')) {
                $frozenProfile['verifiedEducationLicense'] = $entity->edu_license_number;
            }
        }

        $date = $point->format('Y-m-d');
        foreach ($frozenProfile['verifiedVatEvidence'] ?? [] as $evidence) {
            if (isset($evidence['effective_from'], $evidence['effective_until'])
                && $evidence['effective_from'] <= $date && $date < $evidence['effective_until']) {
                $frozenProfile += $evidence;
                break;
            }
        }
        $license = $frozenProfile['verifiedEducationLicense'] ?? null;
        if (($frozenProfile['eduLicenseIssuedAt'] ?? $date) > $date) {
            $license = null;
        }
        $ground = $frozenProfile['exemptionGround'] ?? $frozenProfile['exemption_basis'] ?? match ($regime) {
            'vat_exempt_edu_149' => 'nk_rf_art_149_edu_license',
            'npd' => 'npd',
            'individual_none' => 'individual_none',
            default => null,
        };
        $ground = match ($ground) {
            'edu_art_149_2_14' => 'nk_rf_art_149_edu_license',
            'usn_art_145_exempt' => 'nk_rf_art_145_usn_threshold',
            'npd_422_fz' => 'npd',
            default => $ground,
        };
        $status = $frozenProfile['vatPayerStatus'] ?? $frozenProfile['vat_payer_status'] ?? match ($regime) {
            'usn_vat_5', 'usn_vat_7' => $regime,
            'npd', 'individual_none' => 'exempt',
            default => $ground === 'nk_rf_art_145_usn_threshold' ? 'exempt' : 'standard',
        };

        return new TaxComputationInput($seller, $point, $category, $regime, $status, $ground,
            $license, $frozenProfile['nonEducationalVatStatus'] ?? $frozenProfile['non_educational_vat_status'] ?? 'standard');
    }
}

/** Category comes from the immutable component reference supplied by Billium. */
class RatingComponentTaxCategoryRepository
{
    public function categoryForComponent(string $componentRef): string
    {
        return TaxComputationInput::categoryForComponent($componentRef);
    }
}

/** Reads the same original rated basis that Billium uses to prepare its correction request. */
readonly class OriginalTaxSnapshotRepository
{
    public function __construct(
        private ScheduleOccurrenceAdapter $occurrences,
        private RatingStore $rating,
        private CallerContext $callers,
    ) {}

    /** @return array{TaxSnapshot, string} */
    public function findAndVerify(TaxCorrectionRequest $request): array
    {
        $caller = $this->callers->current();
        if ($caller->sellerRef !== $request->sellerRef || $caller->environment !== $request->environment) {
            throw new DomainException('Original tax snapshot scope mismatch');
        }
        $occurrence = $this->occurrences->find($request->parentOccurrenceRef);
        $basis = $occurrence?->ratedBasisRef === null ? null : $this->rating->basis($occurrence->ratedBasisRef);
        if ($basis !== null) {
            $inputs = $this->rating->inputs($basis);
            foreach ($inputs->taxes as $index => $tax) {
                if ($tax->snapshotRef === $request->originalTaxSnapshotRef
                    && hash_equals(CanonicalJson::digest($tax->snapshot), $request->originalTaxSnapshotDigest)
                    && $tax->snapshot->taxPoint == $request->originalTaxPoint
                    && $tax->snapshot->jurisdiction === $request->jurisdiction) {
                    return [$tax->snapshot, TaxComputationInput::categoryForComponent($inputs->aggregates[$index]->componentRef)];
                }
            }
        }

        throw new DomainException('Original tax snapshot reference, digest or tax point mismatch');
    }
}
