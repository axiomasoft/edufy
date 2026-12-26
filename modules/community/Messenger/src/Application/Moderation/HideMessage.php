<?php

declare(strict_types=1);

namespace Messenger\Application\Moderation;

use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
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
        RuntimeOwnerAdmission::requireFor('community.application.moderation.hidemessage.execute', 'community');

        return DB::transaction(callback: function () use ($channelRef, $messageRef, $moderatorUserId): ModerationRecord {
            $meta = RuntimeOwnerAdmission::resolveCollaborator($this->channelMeta, ChannelMetaStoreRepository::class)->findByChatomRef(chatomChannelRef: $channelRef->ref);

            $record = RuntimeOwnerAdmission::resolveCollaborator($this->records, ModerationRecordStoreRepository::class)->hideByModerator(
                chatomMessageRef: $messageRef->ref,
                moderatorUserId: $moderatorUserId,
                schoolId: $meta?->school_id,
            );

            RuntimeOwnerAdmission::resolveCollaborator($this->gate, MessengerGate::class)->hide(
                channelRef: $channelRef,
                messageRef: $messageRef,
                moderatorUserId: $moderatorUserId,
            );

            return $record;
        });
    }
}
