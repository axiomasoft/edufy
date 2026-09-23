<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Interactive;

use AiCore\Contracts\InteractiveBiometricBoundary;

final class InteractiveBiometricBoundaryManifest implements InteractiveBiometricBoundary
{
    public static function forbiddenPayloadKeys(): array
    {
        return [
            'transcript',
            'image_hash',
            'media_stream',
            'embedding',
            'embeddings',
            'voice_embedding',
            'face_embedding',
            'voice_template',
            'face_template',
            'voice_vector',
            'face_vector',
            'biometric_template',
        ];
    }

    public static function outboundPayloadPaths(): array
    {
        return [
            'Modules/ContentStudio/src/Contracts/GenerationRequest.php',
            'Modules/ContentStudio/src/Infrastructure/Providers',
            'Modules/AiCore/src/Contracts/VoiceSessionRequest.php',
            'Modules/AiCore/src/Infrastructure/Voice',
        ];
    }
}
