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
            'modules/content/ContentStudio/src/Contracts/GenerationRequest.php',
            'modules/content/ContentStudio/src/Infrastructure/Providers',
            'modules/ai/AiCore/src/Contracts/VoiceSessionRequest.php',
            'modules/ai/AiCore/src/Infrastructure/Voice',
        ];
    }
}
