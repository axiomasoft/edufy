<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Enums;

enum VidAssetType: string
{
    case VideoClip = 'video_clip';
    case AudioTrack = 'audio_track';
    case FinalRender = 'final_render';
}
