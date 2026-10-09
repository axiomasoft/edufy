<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Marketplace\Contracts\AuthorStanding;
use Marketplace\Domain\Market\Enums\MktAuthorStatus;
use Marketplace\Domain\Market\Models\MktAuthorProfile;

final readonly class AuthorStandingReader implements AuthorStanding
{
    public function isVerified(string $authorProfileId): bool
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.market.authorstandingreader.isVerified');
        $status = MktAuthorProfile::query()->whereKey($authorProfileId)->value('status');
        $raw = $status instanceof MktAuthorStatus ? $status->value : $status;

        return $raw === MktAuthorStatus::Verified->value;
    }
}
