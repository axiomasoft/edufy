<?php

declare(strict_types=1);

namespace AiCore\Application\Interactive\Media;

use AiCore\Domain\Sessions\Enums\RealtimeMediaMode;
use AiCore\Domain\Sessions\Models\AiSession;
use Carbon\CarbonImmutable;

final readonly class SessionCostAggregate
{
    public function __construct(
        public string $avatarMinutes,
        public string $ttsMinutes,
        public string $libraryMinutes,
        public string $totalMinutes,
    ) {}

    public static function fromSession(AiSession $session): self
    {
        $seconds = $session->started_at === null
            ? 0
            : (int) max(0, $session->started_at->diffInSeconds($session->ended_at ?? CarbonImmutable::now()));
        $total = number_format(intdiv($seconds, 60), 4, '.', '');
        $mode = $session->realtime_media_mode;
        $zero = '0.0000';

        if ($mode === null) {
            return new self(avatarMinutes: $zero, ttsMinutes: $zero, libraryMinutes: $zero, totalMinutes: $zero);
        }

        return new self(
            avatarMinutes: $mode->needsAvatarAdapter() ? $total : $zero,
            ttsMinutes: $total,
            libraryMinutes: $mode === RealtimeMediaMode::LibraryAssist ? $total : $zero,
            totalMinutes: $total,
        );
    }

    public function estimate(): string
    {
        return $this->totalMinutes;
    }

    /** @return array{avatar_minutes: string, tts_minutes: string, library_minutes: string, total_minutes: string} */
    public function toArray(): array
    {
        return [
            'avatar_minutes' => $this->avatarMinutes,
            'tts_minutes' => $this->ttsMinutes,
            'library_minutes' => $this->libraryMinutes,
            'total_minutes' => $this->totalMinutes,
        ];
    }
}
