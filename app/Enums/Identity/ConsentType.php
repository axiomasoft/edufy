<?php

declare(strict_types=1);

namespace App\Enums\Identity;

/**
 * Тип согласия на обработку ПД (ФЗ-152). Голос и камера лица — биометрия, никогда не bundled
 * с базовым согласием; marketing — всегда отдельно.
 */
enum ConsentType: string
{
    case PdProcessing = 'pd_processing';
    case VoiceProcessing = 'voice_processing';
    case CameraNotebook = 'camera_notebook';
    case CameraFace = 'camera_face';
    case Marketing = 'marketing';
}
