<?php

declare(strict_types=1);

namespace Messenger\Application\Gate;

use Messenger\Contracts\ChannelKind;

final readonly class GateConnectionContext
{
    public function __construct(
        public string $actorUserId,
        public string $actorRole,
        public string $targetUserId,
        public string $targetRole,
        public ?string $schoolId = null,
        public ?string $classId = null,
        public ?string $clubId = null,
        public ?string $relatedStudentId = null,
        public ChannelKind $channelKind = ChannelKind::Direct,
    ) {}
}
