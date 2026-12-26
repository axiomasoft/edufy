<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz;

use Commerz\Ports\Privacy\Contracts\PiiCipherPort;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

final readonly class EdufyPiiCipherAdapter implements PiiCipherPort
{
    private const string PREFIX = 'edufy-pii:v1:';

    private const string CIPHER = 'aes-256-gcm';

    private const int NONCE_BYTES = 12;

    private const int TAG_BYTES = 16;

    private string $encryptionKey;

    private string $indexKey;

    public function __construct(#[SensitiveParameter] string $applicationKey)
    {
        $key = str_starts_with($applicationKey, 'base64:') ? base64_decode(substr($applicationKey, 7), true) : false;
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('Commerz PII requires the 32-byte application key.');
        }

        $this->encryptionKey = hash_hkdf('sha256', $key, 32, 'edufy/commerz/pii/encryption/v1');
        $this->indexKey = hash_hkdf('sha256', $key, 32, 'edufy/commerz/pii/blind-index/v1');
    }

    public function encrypt(#[SensitiveParameter] string $plaintext, string $purpose = 'default'): string
    {
        $nonce = random_bytes(self::NONCE_BYTES);
        $encrypted = openssl_encrypt($plaintext, self::CIPHER, $this->encryptionKey, OPENSSL_RAW_DATA,
            $nonce, $tag, self::PREFIX.$purpose, self::TAG_BYTES);
        if ($encrypted === false) {
            throw new RuntimeException('Commerz PII encryption failed.');
        }

        return self::PREFIX.base64_encode($nonce.$tag.$encrypted);
    }

    public function decrypt(#[SensitiveParameter] string $ciphertext, string $purpose = 'default'): string
    {
        $payload = $this->isEncrypted($ciphertext) ? base64_decode(substr($ciphertext, strlen(self::PREFIX)), true) : false;
        if ($payload === false || strlen($payload) < self::NONCE_BYTES + self::TAG_BYTES) {
            throw new InvalidArgumentException('Invalid Commerz PII envelope.');
        }

        $plaintext = openssl_decrypt(substr($payload, self::NONCE_BYTES + self::TAG_BYTES), self::CIPHER,
            $this->encryptionKey, OPENSSL_RAW_DATA, substr($payload, 0, self::NONCE_BYTES),
            substr($payload, self::NONCE_BYTES, self::TAG_BYTES), self::PREFIX.$purpose);
        if ($plaintext === false) {
            throw new InvalidArgumentException('Invalid Commerz PII envelope.');
        }

        return $plaintext;
    }

    public function blindIndex(#[SensitiveParameter] string $value, string $purpose = 'default'): string
    {
        return hash_hmac('sha256', $value, hash_hmac('sha256', $purpose, $this->indexKey, true));
    }

    public function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }
}
