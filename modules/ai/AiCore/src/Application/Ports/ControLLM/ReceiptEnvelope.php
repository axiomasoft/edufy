<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Enums\OperationPurpose;

final readonly class ReceiptEnvelope
{
    public function __construct(
        public AttemptBinding $binding,
        public string $dispatchKey,
        public OperationPurpose $purpose,
        public int $httpStatus,
        public string $rawBody,
    ) {}
}
