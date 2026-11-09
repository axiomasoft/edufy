<?php

declare(strict_types=1);

namespace Files\Application\Permissions;

interface ObjectPermission
{
    /** Exact visibility.check discriminator of the school Clubs verification object (no alias). */
    public const string CLUB_VERIFICATION = 'Clubs\\Domain\\Models\\ClubStaffVerification';

    public const string MESSENGER_MESSAGE = 'messenger_message';

    public function allows(string $ownerService, string $objectType, string $objectId, ?string $accountId, ?string $scopeId, string $purpose, ?int $expectedRevision): bool;
}
