<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ControLLM;

use AiCore\Application\Ports\ControLLM\ReceiptAttestorPort;
use ControLlm\Application\Schema\CanonicalJson;
use LogicException;

final class ProviderReceiptAttestor implements ReceiptAttestorPort
{
    public function attest(string $ref, string $rawReceipt, string $attempt, string $reservationId, int $fence, array $breakdown): array
    {
        $hash = hash('sha256', $rawReceipt);
        $usage = CanonicalJson::hash($breakdown);
        $key = base64_decode((string) config('aicore.receipt_signing_secret'), true);
        if (strlen($key ?: '') !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new LogicException('Missing provider receipt attestation key.');
        }
        try {
            $transcript = CanonicalJson::encode(['controllm.provider_receipt.v1', $ref, $hash, $usage, $attempt, $reservationId, $fence]);

            return ['provider_receipt_ref' => $ref, 'raw_receipt_sha256' => $hash, 'usage_digest' => $usage,
                'provider_attempt_id' => $attempt, 'attestation_signature' => base64_encode(sodium_crypto_sign_detached($transcript, $key))];
        } finally {
            sodium_memzero($key);
        }
    }
}
