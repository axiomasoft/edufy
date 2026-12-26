<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Quotas;

use Edufy\Wire\ErrorCode;
use Edufy\Wire\WireException;
use Tariffler\Core\Data\Ref;

final class SchoolTopupSpilloverService
{
    /** ConfigureFunding takes secondary pools in consumption order, after the primary. */
    public function secondary(Ref $school, array $profile, callable $verifiedBillingProfile, callable $ensurePool): string
    {
        if ($profile['billing_mode'] !== 'delegated_plus_topup' || $profile['school_id'] !== $school->externalId
            || ! $verifiedBillingProfile($school)) {
            throw new WireException(ErrorCode::Forbidden);
        }

        return $ensurePool($school, 'ai_topup');
    }
}
