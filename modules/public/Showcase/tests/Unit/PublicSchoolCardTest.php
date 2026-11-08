<?php

declare(strict_types=1);

namespace Showcase\Tests\Unit;

use Edufy\Runtime\CapabilityUnavailable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Showcase\Infrastructure\Unavailable\Domain\UnavailablePublicSchoolCardOwnerPort;

final class PublicSchoolCardTest extends TestCase
{
    #[Test]
    public function default_public_school_card_owner_port_fails_closed(): void
    {
        $port = new UnavailablePublicSchoolCardOwnerPort();
        try {
            $port->read('school-1', 'ref-1', 1, 'op-1');
            self::fail('Expected CapabilityUnavailable.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('approved_public_card_envelope_and_authority_unavailable', $e->reason);
            self::assertStringContainsString('public.school.public_card', $e->getMessage());
        }
    }
}
