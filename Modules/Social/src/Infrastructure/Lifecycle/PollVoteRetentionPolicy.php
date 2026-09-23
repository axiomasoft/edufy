<?php

declare(strict_types=1);

namespace Social\Infrastructure\Lifecycle;

use Social\Domain\Models\PollVote;

final readonly class PollVoteRetentionPolicy extends AbstractSocialRetentionPolicy
{
    protected function modelClass(): string
    {
        return PollVote::class;
    }

    protected function clearColumns(): array
    {
        return [];
    }
}
