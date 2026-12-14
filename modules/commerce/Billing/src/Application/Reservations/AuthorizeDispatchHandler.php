<?php

declare(strict_types=1);

namespace Billing\Application\Reservations;

use DomainException;

final class AuthorizeDispatchHandler
{
    /** Use the owner's persisted SKU and signed rate card, even when the caller omits its SKU. */
    public static function assertAllowed(string $sku, ?string $rateCardJson = null): void
    {
        $entry = $rateCardJson === null ? [] : json_decode($rateCardJson, true, flags: JSON_THROW_ON_ERROR)['entry'];
        foreach ([$sku, $entry['provider'] ?? '', $entry['model'] ?? '', $entry['sku'] ?? ''] as $value) {
            if (preg_match('/(?:^|[.:_\/-])(?:voice|loqum)(?:$|[.:_\/-])/i', $value)) {
                throw new DomainException('PAID_VOICE_DISABLED_V1');
            }
        }
    }
}
