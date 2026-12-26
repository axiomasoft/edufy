<?php

declare(strict_types=1);

namespace Edufy\Wire\Tests;

use Edufy\Wire\Context\WireContext;
use Edufy\Wire\Context\WireContextHeader;
use Edufy\Wire\Replay\InMemoryRingNonceStore;
use Edufy\Wire\Security\InMemoryKeyRing;
use Edufy\Wire\Security\WireSignatureException;
use Edufy\Wire\Security\WireSignatureVerifier;
use Edufy\Wire\Security\WireSigner;
use Edufy\Wire\WireDeadlineBudget;
use PHPUnit\Framework\TestCase;

final class WireFlexCrmPrimitivesTest extends TestCase
{
    public function test_wire_hmac_context_and_replay_fence(): void
    {
        $ring = new InMemoryKeyRing('k1', ['k1' => str_repeat('a', 40)]);
        $ctx = new WireContext('platform', 'school', 'school.facts.read', 'corr-1', 'organization', 'org-1', 'u-1', 'admin', 1, 1000, '0123456789abcdef', 0);
        $encoded = WireContextHeader::encode($ctx);
        $decoded = WireContextHeader::decode($encoded);
        self::assertSame('platform', $decoded->issuerService);
        self::assertSame(1, $ctx->nextHop('school', 'files', 'fedcba9876543210', 1001)->hopCount);

        $signer = new WireSigner($ring);
        $sig = $signer->sign('POST', '/internal/v1/school/facts', $encoded, '{}');
        $verifier = new WireSignatureVerifier($ring);
        $verifier->verify($sig, 'POST', '/internal/v1/school/facts', $encoded, '{}');

        $nonce = new InMemoryRingNonceStore;
        self::assertTrue($nonce->remember('platform', 'n1', 60));
        self::assertFalse($nonce->remember('platform', 'n1', 60));

        self::assertTrue((new WireDeadlineBudget(250))->canDispatchDownstream());
        self::assertFalse((new WireDeadlineBudget(180))->canDispatchDownstream());

        $this->expectException(WireSignatureException::class);
        $verifier->verify($sig, 'POST', '/internal/v1/school/facts', $encoded, '{"tampered":true}');
    }
}
