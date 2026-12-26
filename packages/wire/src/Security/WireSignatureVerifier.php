<?php

declare(strict_types=1);

namespace Edufy\Wire\Security;

final readonly class WireSignatureVerifier
{
    public function __construct(private KeyRingInterface $keyRing) {}

    public function verify(string $headerValue, string $method, string $path, string $contextHeader, string $canonicalBody): void
    {
        if (preg_match('/^v1;kid=([A-Za-z0-9._-]+);sig=([0-9a-f]{64})$/D', trim($headerValue), $m) !== 1) {
            throw new WireSignatureException('Malformed Wire signature header.');
        }

        $secret = $this->keyRing->secretFor($m[1]);
        if ($secret === null) {
            throw new WireSignatureException(sprintf('Unknown Wire signing key "%s".', $m[1]));
        }

        $expected = hash_hmac('sha256', WireSigner::signingInput($method, $path, $contextHeader, $canonicalBody), $secret);
        if (! hash_equals($expected, $m[2])) {
            throw new WireSignatureException('Wire HMAC signature mismatch.');
        }
    }
}
