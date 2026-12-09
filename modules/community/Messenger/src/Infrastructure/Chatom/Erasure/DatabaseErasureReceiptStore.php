<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Chatom\Erasure;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

final class DatabaseErasureReceiptStore implements ErasureReceiptStore
{
    public function find(string $requestId): ?ErasureCompletionReceipt
    {
        $row = DB::table('msg_erasure_receipts')->where('request_id', $requestId)->first();

        return $row === null ? null : new ErasureCompletionReceipt(
            $row->tenant_id,
            $row->request_id,
            $row->authorization_id,
            $row->subject_user_id,
            $row->scope_kind,
            json_decode($row->spaces_scanned, true, flags: JSON_THROW_ON_ERROR),
            $row->messages_purged,
            $row->tombstones_written,
            new DateTimeImmutable($row->completed_at),
        );
    }

    public function record(ErasureCompletionReceipt $receipt): void
    {
        if (! DB::table('msg_erasure_receipts')->insert([
            'request_id' => $receipt->requestId,
            'tenant_id' => $receipt->tenantId,
            'authorization_id' => $receipt->authorizationId,
            'subject_user_id' => $receipt->subjectUserId,
            'scope_kind' => $receipt->scopeKind,
            'spaces_scanned' => json_encode($receipt->spacesScanned, JSON_THROW_ON_ERROR),
            'messages_purged' => $receipt->messagesPurged,
            'tombstones_written' => $receipt->tombstonesWritten,
            'completed_at' => $receipt->completedAt,
        ])) {
            throw new LogicException('Erasure completion receipt could not be written.');
        }
    }
}
