<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Messenger\Domain\Models\ModerationRecord;

final readonly class ModerationRecordRetentionPolicy extends AbstractMessengerRetentionPolicy
{
    protected function modelClass(): string
    {
        return ModerationRecord::class;
    }

    protected function clearColumns(): array
    {
        return ['hidden_by', 'hidden_at'];
    }
}
