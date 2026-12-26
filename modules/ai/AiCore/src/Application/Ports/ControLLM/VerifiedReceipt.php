<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\UsageReceipt;

final readonly class VerifiedReceipt
{
    public function __construct(
        public UsageReceipt $receipt,
        public string $pinnedReceiptSha256,
        public AttemptBinding $binding,
        public string $path,
    ) {}
}
