<?php

declare(strict_types=1);

namespace Edufy\Wire\Security;

/**
 * HMAC-SHA256 signer for Wire requests and responses (S01/S02): format `v1;kid=<id>;sig=<hex>`.
 */
final readonly class WireSigner
{
    public const string HEADER_NAME = 'X-Wire-Signature';

    public function __construct(private KeyRingInterface $keyRing) {}

    #[\NoDiscard]
    public function sign(string $method, string $path, string $contextHeader, string $canonicalBody): string
    {
        $kid = $this->keyRing->activeKeyId();
        $secret = $this->keyRing->secretFor($kid);
        if ($secret === null) {
            throw new WireSignatureException(sprintf('Active signing key "%s" missing from keyring.', $kid));
        }

        $payload = self::signingInput($method, $path, $contextHeader, $canonicalBody);
        $sig = hash_hmac('sha256', $payload, $secret);

        return sprintf('v1;kid=%s;sig=%s', $kid, $sig);
    }

    #[\NoDiscard]
    public static function signingInput(string $method, string $path, string $contextHeader, string $canonicalBody): string
    {
        return strtoupper($method)."\n".$path."\n".$contextHeader."\n".hash('sha256', $canonicalBody);
    }
}
