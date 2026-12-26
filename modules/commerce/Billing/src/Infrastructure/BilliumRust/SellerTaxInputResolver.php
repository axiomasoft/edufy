<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billing\Domain\Models\LegalEntity;
use Billing\Domain\Tax\TaxComputationInput;
use DateTimeImmutable;

/** Neutral seller tax input resolver replacing legacy Rating tax snapshot adapters. */
final class SellerTaxInputResolver
{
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
