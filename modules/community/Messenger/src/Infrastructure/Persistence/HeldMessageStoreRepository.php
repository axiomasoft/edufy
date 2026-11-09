<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Persistence;

use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Ports\Moderation\HeldMessageReports;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Chatom\HeldMessageIdentity;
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
            // A retried hold of the same client message reuses one moderation report (stable held message key).
            $key = $clientMessageId === null ? null : self::heldMessageKey($channelRef, $clientMessageId);
            $reportId = $this->reports()->open(schoolId: $schoolId, senderId: $senderId, heldMessageKey: $key);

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

    /** Refuse changed proposals before another owner request; replay never grants publication. */
    public function existing(string $key, string $hash): ?HeldMessage
    {
        $held = HeldMessage::query()->where('source_key', $key)->first();

        if ($held !== null && ! hash_equals($held->source_hash ?? '', $hash)) {
            throw ReceiptConflictException::fromCode(ReceiptCode::FingerprintMismatch);
        }

        return $held;
    }

    /** Prescreen/report IO precedes local SQL; one immutable local identity survives a lost ACK.
     * @param array<array-key, mixed> $attachments */
    public function capturePrescreen(string $channel, string $sender, string $body, ?string $client,
        ?string $school, string $request, string $prescreen, bool $blocked, array $attachments = []): HeldMessage
    {
        OwnerAdmission::require('community.infrastructure.persistence.heldmessagestorerepository.createHeldWithReport');

        if (DB::transactionLevel() !== 0 || ($client !== null && (strlen($client) > 100 || $client === ''))) {
            throw new AuthorizationException('MESSENGER_HELD_INPUT_INVALID');
        }
        $key = HeldMessageIdentity::key($school, $channel, $sender, $client, $request);
        $hash = HeldMessageIdentity::fingerprint($key, $body, $attachments);
        $existing = $this->existing($key, $hash);

        if ($existing !== null) {
            return $existing;
        }
        $report = $this->reports()->open($school, $sender,
            self::heldMessageKey($channel, $key));

        return DB::transaction(function () use ($key, $hash, $channel, $sender, $body, $client, $school, $request, $prescreen, $blocked, $report, $attachments): HeldMessage {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['messenger:held:'.$key]);
            $existing = $this->existing($key, $hash);

            if ($existing !== null) {
                return $existing;
            }

            return HeldMessage::query()->create(['chatom_channel_ref' => $channel, 'sender_id' => $sender,
                'body' => $body, 'attachments' => $attachments === [] ? null : $attachments, 'client_message_id' => $client ?? 'held:'.$key,
                'school_id' => $school, 'source_key' => $key, 'source_hash' => $hash,
                'prescreen_request_id' => $request, 'prescreen_id' => $prescreen, 'report_id' => $report,
                'status' => $blocked ? HeldMessageStatus::Blocked : HeldMessageStatus::Held,
                'verdict' => $blocked ? HeldMessageVerdict::HardBlock : HeldMessageVerdict::QueueToHuman]);
        });
    }

    public function markReleased(HeldMessage $held, string $releasedMessageRef, ?string $releasedBy = null): HeldMessage
    {
        OwnerAdmission::require('community.infrastructure.persistence.heldmessagestorerepository.markReleased');
        $held->forceFill([
            'status' => HeldMessageStatus::Released,
            'released_message_ref' => $releasedMessageRef,
            'released_by' => $releasedBy,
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

    private function reports(): HeldMessageReports
    {
        return OwnerAdmission::resolve(dependency: $this->reports, contract: HeldMessageReports::class);
    }
}
