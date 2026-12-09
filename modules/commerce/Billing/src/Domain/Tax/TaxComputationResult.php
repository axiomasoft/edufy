<?php

declare(strict_types=1);

namespace Billing\Domain\Tax;

final readonly class TaxComputationResult
{
    public function __construct(
        public TaxPolicyVersion $version,
        public string $effectiveFrom,
        public string $payerVatStatus,
        public string $operationCategory,
        public ?string $exemptionGround,
        public string $taxCode,
        public int $rateBps,
        public ?string $noTaxReason = null,
    ) {}

    public function rateDecimal(): string
    {
        return sprintf('0.%04d', $this->rateBps);
    }

    /** @return array<string, int|string|null> */
    public function evidence(): array
    {
        return [
            'policy_version' => $this->version->value,
            'effective_from' => $this->effectiveFrom,
            'payer_vat_status' => $this->payerVatStatus,
            'operation_category' => $this->operationCategory,
            'exemption_ground' => $this->exemptionGround,
            'tax_code' => $this->taxCode,
            'rate_bps' => $this->rateBps,
        ];
    }
}
