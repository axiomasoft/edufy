<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Ai\TranscriptAuthority;

final class AiTranscriptAuthority implements TranscriptAuthority
{
    public function current(string $channel, string $account, string $purpose, ?string $credential = null): array
    {
        throw new CapabilityUnavailable('community.chatom.transcript', 'ai', 'transcript_composition_required');
    }
}
