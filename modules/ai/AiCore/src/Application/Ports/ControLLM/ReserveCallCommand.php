<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use ControLlm\Domain\Dto\Metering\AttributionContext;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\SignedRateCardSnapshot;
use ControLlm\Domain\Dto\Metering\UsageUpperBounds;

final readonly class ReserveCallCommand
{
    public function __construct(
        public string $callId,
        public string $physicalCallId,
        public string $logicalRequestId,
        public int $attemptNo,
        public string $externalReserveKey,
        public string $tenantRef,
        public SignedRateCardSnapshot $rateCard,
        public ModelSpec $model,
        public string $providerCurrency,
        public int $creditScale,
        public UsageUpperBounds $bounds,
        public ?AttributionContext $attribution = null,
    ) {}
}
