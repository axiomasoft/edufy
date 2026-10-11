<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Persistence;

use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Moderation\HeldMessageReports;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Composition\OwnerAdmission;

final class HeldMessageStoreRepository
{
    public function __construct(private readonly HeldMessageReports|false|null $reports = null) {}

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
        OwnerAdmission::require('community.infrastructure.persistence.heldmessagestorerepository.createHeldWithReport');

        return DB::transaction(function () use ($channelRef, $senderId, $verdict, $status, $body, $attachments, $clientMessageId, $schoolId): HeldMessage {
            // C5.1: a retried hold of the same client message reuses one moderation report (stable held message key).
            $key = $clientMessageId === null ? null : self::heldMessageKey($channelRef, $clientMessageId);
            $reportId = OwnerAdmission::resolve($this->reports, HeldMessageReports::class)->open(schoolId: $schoolId, senderId: $senderId, heldMessageKey: $key);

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
        OwnerAdmission::require('community.infrastructure.persistence.heldmessagestorerepository.markReleased');
        $held->forceFill([
            'status' => HeldMessageStatus::Released,
            'released_message_ref' => $releasedMessageRef,
        ])->save();

        return $held->refresh();
    }

    /** Deterministic RFC 9562 version 8 UUID of the held client message (sha256 of channel and client message id). */
    private static function heldMessageKey(string $channelRef, string $clientMessageId): string
    {
        $hex = hash('sha256', 'edufy:messenger:held:'.$channelRef.'|'.$clientMessageId);
        $hex[12] = '8';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }
}
