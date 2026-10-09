<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom;

use Chatom\Panels\ChatPanelProvider;
use Chatom\Panels\Panel;
use Chatom\Pipeline\Pipes\ApplyContentFilters;
use Chatom\Pipeline\Pipes\AttachExtensions;
use Chatom\Pipeline\Pipes\AuthorizeSender;
use Chatom\Pipeline\Pipes\BroadcastMessage;
use Chatom\Pipeline\Pipes\EnforceRateLimit;
use Chatom\Pipeline\Pipes\NormalizeContent;
use Chatom\Pipeline\Pipes\NotifyOfflineMembers;
use Chatom\Pipeline\Pipes\ParseMentions;
use Chatom\Pipeline\Pipes\PersistAttachments;
use Chatom\Pipeline\Pipes\PersistMentions;
use Chatom\Pipeline\Pipes\PersistMessage;
use Chatom\Pipeline\Pipes\TriggerWebhooks;
use Chatom\Pipeline\Pipes\ValidateAttachments;
use Chatom\Pipeline\Pipes\ValidateContent;
use Messenger\Infrastructure\Chatom\Pipes\PrescreenGatePipe;
use Messenger\Infrastructure\Chatom\Pipes\RecordModerationPipe;
use Messenger\Infrastructure\Chatom\Policies\SchoolChannelPolicy;
use Messenger\Infrastructure\Chatom\Policies\SchoolMessagePolicy;

final class SchoolMessengerPanel extends ChatPanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id(id: ChatomMessengerDriver::PANEL)
            ->idStrategy(strategy: 'uuid7')
            ->channelType(type: 'edufy_group')
            ->channelTypes(keys: ['direct', 'edufy_group', 'edufy_announcement'])
            ->policies(map: [
                'channel' => SchoolChannelPolicy::class,
                'message' => SchoolMessagePolicy::class,
            ])
            ->pipeline(pipes: [
                ValidateContent::class,
                NormalizeContent::class,
                ParseMentions::class,
                AuthorizeSender::class,
                ValidateAttachments::class,
                ApplyContentFilters::class,
                EnforceRateLimit::class,
                PrescreenGatePipe::class,
                PersistMessage::class,
                PersistMentions::class,
                PersistAttachments::class,
                AttachExtensions::class,
                RecordModerationPipe::class,
                BroadcastMessage::class,
                TriggerWebhooks::class,
                NotifyOfflineMembers::class,
            ]);
    }
}
