<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter;

use Ramsey\Uuid\Uuid;
use RuntimeException;
use SensitiveParameter;
use Vaulter\Media\Encryption\KeyManagementPort;

final class EdufyKeyManagementPort implements KeyManagementPort
{
    public function wrap(#[SensitiveParameter] string $dek): array
    {
        if (strlen($dek) !== 32) {
            throw new RuntimeException('Expected a 32-byte DEK.');
        }
        $kek = $this->derive(config('app.key'));
        $id = $this->id($kek);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return ['key_id' => $id, 'wrapped_dek' => $nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($dek, $id, $nonce, $kek)];
    }

    public function unwrap(int|string $keyId, #[SensitiveParameter] string $wrappedDek): string
    {
        $length = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($wrappedDek) !== $length + 32 + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new RuntimeException('Invalid Vaulter DEK envelope.');
        }
        foreach ([config('app.key'), ...config('app.previous_keys', [])] as $secret) {
            $kek = $this->derive($secret);
            if ($this->id($kek) === $keyId) {
                $dek = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($wrappedDek, $length), $keyId, substr($wrappedDek, 0, $length), $kek);

                return $dek !== false ? $dek : throw new RuntimeException('Invalid Vaulter DEK envelope.');
            }
        }
        throw new RuntimeException('Vaulter KEK is unavailable.');
    }

    /** FileSecrets loads the active application secret before Laravel configuration. */
    private function derive(#[SensitiveParameter] mixed $secret): string
    {
        if (is_string($secret) && str_starts_with($secret, 'base64:')) {
            $secret = base64_decode(substr($secret, 7), true);
        }
        if (! is_string($secret) || strlen($secret) !== 32) {
            throw new RuntimeException('Invalid Files key material.');
        }

        return hash_hkdf('sha256', $secret, 32, 'edufy/files/vaulter/kek/v1');
    }

    private function id(#[SensitiveParameter] string $kek): string
    {
        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'edufy/files/vaulter/'.hash('sha256', $kek))->toString();
    }
}
