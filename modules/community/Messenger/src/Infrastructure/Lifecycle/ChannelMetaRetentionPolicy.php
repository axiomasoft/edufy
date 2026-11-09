<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Messenger\Domain\Models\ChannelMeta;

final readonly class ChannelMetaRetentionPolicy extends AbstractMessengerRetentionPolicy
{
    public function settingKey(): string
    {
        return 'privacy.msg_metadata_retention_days';
    }

    protected function modelClass(): string
    {
        return ChannelMeta::class;
    }

    protected function clearColumns(): array
    {
        return ['provisioned_by'];
    }
}
