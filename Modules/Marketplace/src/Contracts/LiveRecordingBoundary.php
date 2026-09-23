<?php

declare(strict_types=1);

namespace Marketplace\Contracts;

/**
 * Live session recordings and media streams are ordinary personal data, not biometrics,
 * until passed into identification or recognition contours (152-FZ art. 11; D166).
 *
 * @see MarketplaceBiometricBoundaryTest
 */
interface LiveRecordingBoundary
{
    /** @return list<string> Consumer contract FQCNs that must never receive live recording payloads. */
    public static function forbiddenBiometricConsumers(): array;
}
