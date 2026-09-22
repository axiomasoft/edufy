<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Enums;

enum RealtimeMediaMode: string
{
    case Hybrid = 'hybrid';
    case AvatarStream = 'avatar_stream';
    case LibraryAssist = 'library_assist';
    case AudioOnly = 'audio_only';
}
