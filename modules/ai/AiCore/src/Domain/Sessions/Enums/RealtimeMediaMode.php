<?php

declare(strict_types=1);

namespace AiCore\Domain\Sessions\Enums;

enum RealtimeMediaMode: string
{
    case Hybrid = 'hybrid';
    case AvatarStream = 'avatar_stream';
    case LibraryAssist = 'library_assist';
    case AudioOnly = 'audio_only';

    public function rank(): int
    {
        return match ($this) {
            self::AudioOnly => 0,
            self::LibraryAssist => 1,
            self::AvatarStream => 2,
            self::Hybrid => 3,
        };
    }

    public function lowest(self $other): self
    {
        return $this->rank() <= $other->rank() ? $this : $other;
    }

    public function needsAvatarAdapter(): bool
    {
        return $this->rank() >= self::AvatarStream->rank();
    }
}
