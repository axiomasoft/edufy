<?php

declare(strict_types=1);

namespace Billing\Infrastructure\ControLLM;

use ControLlm\Application\Schema\CanonicalJson;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;

final class ProviderReceiptProofVerifier
{
    public function verify(array $proof, string $attempt, string $reservationId, int $fence, array $breakdown): void
    {
        $key = base64_decode((string) config('edufy-billing-host.controllm.receipt_public_credential'), true);
        $signature = base64_decode($proof['attestation_signature'], true);
        $usage = CanonicalJson::hash($breakdown);
        $transcript = CanonicalJson::encode(['controllm.provider_receipt.v1', $proof['provider_receipt_ref'], $proof['raw_receipt_sha256'],
            $usage, $attempt, $reservationId, $fence]);
        if (! hash_equals($attempt, $proof['provider_attempt_id']) || ! hash_equals($usage, $proof['usage_digest'])
            || strlen($key ?: '') !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature ?: '') !== SODIUM_CRYPTO_SIGN_BYTES
            || ! sodium_crypto_sign_verify_detached($signature, $transcript, $key)) {
            throw new WireException(ErrorCode::Forbidden);
        }
    }
}
