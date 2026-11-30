<?php

declare(strict_types=1);

namespace Billing\Domain\Tax;

use DomainException;

final class RussianTaxCalculator
{
    public function resolveRule(TaxComputationInput $input): TaxComputationResult
    {
        $version = TaxPolicyVersion::at($input->taxPoint);
        $category = $input->operationCategory;
        $usn = in_array($input->taxRegime, ['usn_6', 'usn_15', 'usn_vat_5', 'usn_vat_7'], true);
        $education = $input->exemptionGround === 'nk_rf_art_149_edu_license';
        $status = $education && !in_array($category, ['licensed_education', 'educational_licensed'], true)
            ? $input->nonEducationalVatStatus : $input->payerVatStatus;

        $exemption = match (true) {
            $education && in_array($category, ['licensed_education', 'educational_licensed'], true)
                && trim($input->verifiedEducationLicense ?? '') !== '' =>
                    ['nk_rf_art_149_edu_license', 'RU_EXEMPT_EDU_ART_149_2_14', 'Без НДС (пп. 14 п. 2 ст. 149 НК РФ)'],
            $usn && $status === 'exempt' && $input->exemptionGround === 'nk_rf_art_145_usn_threshold' =>
                    ['nk_rf_art_145_usn_threshold', 'RU_EXEMPT_USN_ART_145', 'Без НДС (ст. 145 НК РФ)'],
            $input->taxRegime === 'npd' && $status === 'exempt' && $input->exemptionGround === 'npd' =>
                    ['npd', 'RU_EXEMPT_NPD_422_FZ', 'Без НДС (НПД, 422-ФЗ)'],
            $input->taxRegime === 'individual_none' && $status === 'exempt' && $input->exemptionGround === 'individual_none' =>
                    ['individual_none', 'RU_EXEMPT_INDIVIDUAL', 'Без НДС (физическое лицо)'],
            default => null,
        };
        if ($exemption !== null) {
            return new TaxComputationResult($version, $version->effectiveFrom(), $status, $category,
                $exemption[0], $exemption[1], 0, $exemption[2]);
        }

        [$rate, $code, $effectiveFrom] = match (true) {
            $category === 'zero_rated_export' && ($status === 'standard' || ($usn && in_array($status, ['usn_vat_5', 'usn_vat_7'], true))) =>
                [0, 'RU_VAT_0', $version->effectiveFrom()],
            $status === 'usn_vat_5' && $usn => [500, 'RU_USN_VAT_5', '2025-01-01'],
            $status === 'usn_vat_7' && $usn => [700, 'RU_USN_VAT_7', '2025-01-01'],
            $status === 'standard' && $category === 'reduced_vat_goods' => [1000, 'RU_VAT_10', $version->effectiveFrom()],
            $status === 'standard' => [$version->standardRate(), 'RU_VAT_'.intdiv($version->standardRate(), 100), $version->effectiveFrom()],
            default => throw new DomainException('VAT status requires a supported rate or verified exemption'),
        };

        return new TaxComputationResult($version, $effectiveFrom, $status, $category, null, $code, $rate);
    }
}
