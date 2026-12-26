<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Enums\OperationPurpose;

interface ReceiptStorePort
{
    public function put(ReceiptEnvelope $envelope, ModelSpec $spec): VerifiedReceipt;

    public function inspect(
        AttemptBinding|string $bindingOrPath,
        ?string $pinnedSha256 = null,
        ?string $dispatchKey = null,
        ?OperationPurpose $purpose = null,
        ?ModelSpec $spec = null,
    ): VerifiedReceipt|string|null;
}
