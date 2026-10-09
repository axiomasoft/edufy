<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Live;

use Marketplace\Contracts\LiveRecordingBoundary;

final class LiveRecordingBoundaryManifest implements LiveRecordingBoundary
{
    public static function forbiddenBiometricConsumers(): array
    {
        return [
            'AiCore\\Contracts\\InteractiveBiometricBoundary',
        ];
    }
}
