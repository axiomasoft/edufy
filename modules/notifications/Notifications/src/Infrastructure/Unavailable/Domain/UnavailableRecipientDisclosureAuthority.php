<?php

declare(strict_types=1);

namespace Notifications\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Notifications\Contracts\RecipientDisclosureAuthorityPort;

final readonly class UnavailableRecipientDisclosureAuthority implements RecipientDisclosureAuthorityPort
{
    public function authorizeRecipientDisclosure(
        string $callerService,
        string $category,
        string $purpose,
        string $audienceRef,
        int $visibilityRevision,
        array $recipientIds,
    ): array {
        throw new CapabilityUnavailable(
            'notifications.delivery.recipient_authority',
            'identity',
            'ld7_recipient_disclosure_authority_unavailable',
        );
    }

    public function eraseExternalProviderReceipt(
        string $providerKey,
        string $subjectUserId,
    ): array {
        throw new CapabilityUnavailable(
            'notifications.lifecycle.external_provider_erasure',
            'notifications',
            'ld8_external_provider_erasure_custody_unavailable',
        );
    }
}
