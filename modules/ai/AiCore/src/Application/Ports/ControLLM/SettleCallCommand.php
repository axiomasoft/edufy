<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

final readonly class SettleCallCommand
{
    public function __construct(
        public string $callId,
        public ?VerifiedReceipt $receipt = null,
    ) {}
}
