<?php

declare(strict_types=1);

namespace ContentStudio\Domain\Content\Enums;

enum VidJobType: string
{
    case VideoGen = 'video_gen';
    case Tts = 'tts';
    case ConsistencyCheck = 'consistency_check';
    case Assembly = 'assembly';
}
