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
        private MessengerGate|false|null $gate = null,
        private ModerationRecordStoreRepository|false|null $records = null,
        private ChannelMetaStoreRepository|false|null $channelMeta = null,
    ) {}

    public function execute(
        MessengerChannelRef $channelRef,
        MessengerMessageRef $messageRef,
        string $moderatorUserId,
    ): ModerationRecord {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.application.moderation.hidemessage.execute');
        return DB::transaction(callback: function () use ($channelRef, $messageRef, $moderatorUserId): ModerationRecord {
            $meta = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->channelMeta, \Messenger\Infrastructure\Persistence\ChannelMetaStoreRepository::class)->findByChatomRef(chatomChannelRef: $channelRef->ref);

            $record = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->records, \Messenger\Infrastructure\Persistence\ModerationRecordStoreRepository::class)->hideByModerator(
                chatomMessageRef: $messageRef->ref,
                moderatorUserId: $moderatorUserId,
                schoolId: $meta?->school_id,
            );

            \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->gate, \Messenger\Application\Gate\MessengerGate::class)->hide(
                channelRef: $channelRef,
                messageRef: $messageRef,
                moderatorUserId: $moderatorUserId,
            );

            return $record;
        });
    }
}
