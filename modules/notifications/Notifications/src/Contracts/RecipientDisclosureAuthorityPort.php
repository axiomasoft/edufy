<?php

declare(strict_types=1);

namespace Notifications\Contracts;

/**
 * LD7 & LD8: External azguard current recipient/object/purpose disclosure authority and external provider erasure custody port (I23).
 */
interface RecipientDisclosureAuthorityPort
{
    /**
     * @param  list<string>  $recipientIds
     * @return array{
     *     allowed: bool,
     *     reason: ?string,
     *     authorized_recipient_ids: list<string>,
     *     current_revision: int
     * }
     */
    public function authorizeRecipientDisclosure(
        string $callerService,
        string $category,
        string $purpose,
        string $audienceRef,
        int $visibilityRevision,
        array $recipientIds,
    ): array;

    /**
     * @return array{
     *     status: 'deleted'|'retained_lawful'|'unverified_remote_erasure',
     *     reason: ?string
     * }
     */
    public function eraseExternalProviderReceipt(
        string $providerKey,
        string $subjectUserId,
    ): array;
}
