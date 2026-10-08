<?php

declare(strict_types=1);

namespace Messenger\Application\Moderation;

use Illuminate\Support\Facades\DB;
use Messenger\Application\Gate\MessengerGate;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository;
use Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository;

final readonly class HideMessage
{
    public function __construct(
        private MessengerGate $gate,
        private ModerationRecordStoreRepository $records,
        private ChannelMetaStoreRepository $channelMeta,
    ) {}

    public function execute(
        MessengerChannelRef $channelRef,
        MessengerMessageRef $messageRef,
        string $moderatorUserId,
    ): ModerationRecord {
        return DB::transaction(callback: function () use ($channelRef, $messageRef, $moderatorUserId): ModerationRecord {
            $meta = $this->channelMeta->findByChatomRef(chatomChannelRef: $channelRef->ref);

            $record = $this->records->hideByModerator(
                chatomMessageRef: $messageRef->ref,
                moderatorUserId: $moderatorUserId,
                schoolId: $meta?->school_id,
            );

            $this->gate->hide(
                channelRef: $channelRef,
                messageRef: $messageRef,
                moderatorUserId: $moderatorUserId,
            );

            return $record;
        });
    }
}
