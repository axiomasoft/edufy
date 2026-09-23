<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Messenger\Domain\Models\HeldMessage;

final readonly class HeldMessageRetentionPolicy extends AbstractMessengerRetentionPolicy
{
    protected function modelClass(): string
    {
        return HeldMessage::class;
    }

    protected function clearColumns(): array
    {
        return ['body', 'attachments'];
    }
}
