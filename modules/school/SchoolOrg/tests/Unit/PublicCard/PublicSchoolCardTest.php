<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Unit\PublicCard;

use Edufy\Runtime\CapabilityUnavailable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailablePublicCardAuthorityPort;

final class PublicSchoolCardTest extends TestCase
{
    #[Test]
    public function default_public_card_authority_port_fails_closed(): void
    {
        $port = new UnavailablePublicCardAuthorityPort();
        try {
            $port->authorizePublicCardMutation('admin-1', 'school-1', 'publish');
            self::fail('Expected CapabilityUnavailable.');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('approved_public_card_envelope_and_authority_unavailable', $e->reason);
        }
    }
}
