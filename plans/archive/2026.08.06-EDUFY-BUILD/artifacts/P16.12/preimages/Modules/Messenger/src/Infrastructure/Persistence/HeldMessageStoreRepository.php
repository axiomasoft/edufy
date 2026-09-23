<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\HeldMessage;
use Moderation\Domain\Enums\ReportReason;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;

final class HeldMessageStoreRepository
{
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
        return DB::transaction(function () use ($channelRef, $senderId, $verdict, $status, $body, $attachments, $clientMessageId, $schoolId): HeldMessage {
            $report = Report::query()->create([
                'school_id' => $schoolId,
                'reporter_id' => $senderId,
                'reportable_type' => 'users',
                'reportable_id' => $senderId,
                'reason' => ReportReason::Inappropriate,
                'status' => ReportStatus::Open,
            ]);

            return HeldMessage::query()->create([
                'chatom_channel_ref' => $channelRef,
                'sender_id' => $senderId,
                'body' => $body,
                'attachments' => $attachments,
                'client_message_id' => $clientMessageId,
                'status' => $status,
                'verdict' => $verdict,
                'report_id' => $report->id,
            ]);
        });
    }

    public function markReleased(HeldMessage $held, string $releasedMessageRef): HeldMessage
    {
        $held->forceFill([
            'status' => HeldMessageStatus::Released,
            'released_message_ref' => $releasedMessageRef,
        ])->save();

        return $held->refresh();
    }
}
