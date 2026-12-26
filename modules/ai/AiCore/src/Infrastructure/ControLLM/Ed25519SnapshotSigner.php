<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\ControLLM;

use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use DateTimeImmutable;
use LogicException;

final class Ed25519SnapshotSigner
{
    public function sign(array $card, string $issuer, string $keyId, DateTimeImmutable $issuedAt): array
    {
        if ($card['issuer_key_id'] !== $keyId || $issuer !== config('aicore.rate_cards.issuer')
            || $keyId !== config('aicore.rate_cards.key_id')) {
            throw new LogicException('Rate card issuer/key mismatch.');
        }
        CanonicalJson::assertNoFloats($card);
        $json = CanonicalJson::encode($card);
        $hash = hash('sha256', $json);
        $issued = RateCardSnapshot::timestamp($issuedAt);
        $transcript = implode("\n", ['controllm.rate_card_snapshot.v1', $issuer, $keyId, $issued, $card['valid_until'], $hash, $json]);
        $key = base64_decode((string) config('aicore.rate_cards.secret'), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new LogicException('Missing Ed25519 rate card signing credential.');
        }
        try {
            return ['issuer_id' => $issuer, 'issuer_key_id' => $keyId, 'issued_at' => $issued, 'valid_until' => $card['valid_until'],
                'canonical_snapshot_json' => $json, 'snapshot_sha256' => $hash, 'signature_base64' => base64_encode(sodium_crypto_sign_detached($transcript, $key))];
        } finally {
            sodium_memzero($key);
        }
    }
}
