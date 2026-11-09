<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Infrastructure\Unavailable\Domain\UnavailableRecipientDisclosureAuthority;

it('fails closed in UnavailableRecipientDisclosureAuthority when erasing external provider receipt', function (): void {
    $adapter = new UnavailableRecipientDisclosureAuthority;

    try {
        $adapter->eraseExternalProviderReceipt('pk-1', 'u1');
        $this->fail('Expected CapabilityUnavailable.');
    } catch (CapabilityUnavailable $e) {
        expect($e->getMessage())->toContain('notifications.lifecycle.external_provider_erasure');
    }
});
