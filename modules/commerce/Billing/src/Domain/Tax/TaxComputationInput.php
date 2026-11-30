<?php

declare(strict_types=1);

namespace Billing\Domain\Tax;

use DateTimeImmutable;

final readonly class TaxComputationInput
{
    public function __construct(
        public string $sellerRef,
        public DateTimeImmutable $taxPoint,
        public string $operationCategory,
        public string $taxRegime,
        public string $payerVatStatus = 'standard',
        public ?string $exemptionGround = null,
        public ?string $verifiedEducationLicense = null,
        public string $nonEducationalVatStatus = 'standard',
    ) {}

    public static function categoryForComponent(string $componentRef): string
    {
        return match (true) {
            str_starts_with($componentRef, 'edu.licensed.') => 'licensed_education',
            str_starts_with($componentRef, 'ai.credits') => 'digital_credits',
            str_starts_with($componentRef, 'merch.') => 'physical_goods',
            str_starts_with($componentRef, 'goods.reduced_vat.') => 'reduced_vat_goods',
            str_starts_with($componentRef, 'goods.zero_vat.') => 'zero_rated_export',
            default => 'general_service',
        };
    }
}
