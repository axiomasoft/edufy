<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Messenger\Domain\Models\ChannelMeta;

final readonly class ChannelMetaRetentionPolicy extends AbstractMessengerRetentionPolicy
{
    protected function modelClass(): string
    {
        return ChannelMeta::class;
    }

    protected function clearColumns(): array
    {
        return ['provisioned_by'];
    }
}
