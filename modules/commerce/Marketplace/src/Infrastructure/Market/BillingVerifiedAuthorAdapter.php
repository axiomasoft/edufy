<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Billing\Contracts\Segments\VerifiedAuthorPort;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;

final class BillingVerifiedAuthorAdapter implements VerifiedAuthorPort
{
    public function isVerifiedAuthorForUser(string $userId): bool
    {
        return MktAuthorProfile::query()->where('user_id', $userId)
            ->where('status', MktAuthorStatus::Verified->value)
            ->whereNotNull('verified_at')->exists();
    }
}
