<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Infrastructure\Unavailable\Domain\UnavailableRecipientDisclosureAuthority;

it('fails closed in UnavailableRecipientDisclosureAuthority when authorizing recipient disclosure', function (): void {
    $adapter = new UnavailableRecipientDisclosureAuthority;

    try {
        $adapter->authorizeRecipientDisclosure('ai', 'learning_expiry', 'ai.learning_expiry.notice', 'expiry:u1:1', 1, ['p1']);
        $this->fail('Expected CapabilityUnavailable.');
    } catch (CapabilityUnavailable $e) {
        expect($e->getMessage())->toContain('notifications.delivery.recipient_authority');
    }
});
