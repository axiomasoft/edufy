<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Messenger\Domain\Models\BridgeEvent;

final readonly class BridgeEventRetentionPolicy extends AbstractMessengerRetentionPolicy
{
    protected function modelClass(): string
    {
        return BridgeEvent::class;
    }

    protected function clearColumns(): array
    {
        return ['chatom_message_ref'];
    }
}
