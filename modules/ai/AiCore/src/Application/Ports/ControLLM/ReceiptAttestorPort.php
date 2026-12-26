<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\ControLLM;

/** Application port for signing provider usage receipts. */
interface ReceiptAttestorPort
{
    public function attest(string $ref, string $rawReceipt, string $attempt, string $reservationId, int $fence, array $breakdown): array;
}
