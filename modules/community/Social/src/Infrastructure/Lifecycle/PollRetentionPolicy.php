<?php

declare(strict_types=1);

namespace Social\Infrastructure\Lifecycle;

use Social\Domain\Models\Poll;

final readonly class PollRetentionPolicy extends AbstractSocialRetentionPolicy
{
    protected function modelClass(): string
    {
        return Poll::class;
    }

    protected function clearColumns(): array
    {
        return ['question', 'options'];
    }
}
