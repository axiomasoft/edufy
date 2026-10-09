<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\HeldMessage;
use Moderation\Application\Reports\HeldMessageReportWriter;

final class HeldMessageStoreRepository
{
    public function __construct(private readonly HeldMessageReportWriter|false|null $reports = null) {}

    /**
     * @param  array<int, array<string, mixed>>|null  $attachments
     */
    public function createHeldWithReport(
        string $channelRef,
        string $senderId,
        HeldMessageVerdict $verdict,
        HeldMessageStatus $status,
        ?string $body = null,
        ?array $attachments = null,
        ?string $clientMessageId = null,
        ?string $schoolId = null,
    ): HeldMessage {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.persistence.heldmessagestorerepository.createHeldWithReport');
        return DB::transaction(function () use ($channelRef, $senderId, $verdict, $status, $body, $attachments, $clientMessageId, $schoolId): HeldMessage {
            $reportId = \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->reports, \Moderation\Application\Reports\HeldMessageReportWriter::class)->open(schoolId: $schoolId, senderId: $senderId);

            return HeldMessage::query()->create([
                'chatom_channel_ref' => $channelRef,
                'sender_id' => $senderId,
                'body' => $body,
                'attachments' => $attachments,
                'client_message_id' => $clientMessageId,
                'status' => $status,
                'verdict' => $verdict,
                'report_id' => $reportId,
            ]);
        });
    }

    public function markReleased(HeldMessage $held, string $releasedMessageRef): HeldMessage
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.persistence.heldmessagestorerepository.markReleased');
        $held->forceFill([
            'status' => HeldMessageStatus::Released,
            'released_message_ref' => $releasedMessageRef,
        ])->save();

        return $held->refresh();
    }
}
