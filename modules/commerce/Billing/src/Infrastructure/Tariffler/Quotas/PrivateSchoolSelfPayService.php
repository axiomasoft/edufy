<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Quotas;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Quotas\Enums\PoolMode;

final class PrivateSchoolSelfPayService
{
    public function configure(Ref $school, array $profile, FundingMode $fundingMode, string $seats, string $bytes, callable $ensurePool): string
    {
        if ($profile['ownership_kind'] !== 'private' || $profile['billing_mode'] !== 'self_pay'
            || $profile['school_id'] !== $school->externalId || $fundingMode !== FundingMode::SelfPay) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $ensurePool($school, 'seats', 'tariffler.seats', PoolMode::Seats, $seats);
        $ensurePool($school, 'capacity', 'tariffler.storage_bytes', PoolMode::Capacity, $bytes);

        return $ensurePool($school);
    }
}
