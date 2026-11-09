<?php

declare(strict_types=1);

namespace Files\Infrastructure\Lifecycle;

use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;
use Edufy\Kernel\Lifecycle\RetentionHoldReader;
use Files\Contracts\AttachmentRetentionFacts;
use Files\Infrastructure\Composition\AttachmentOwnerAdmission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

final readonly class AttachmentRetentionHoldReader implements AttachmentRetentionFacts, RetentionHoldReader
{
    public function __construct(private AttachmentOwnerAdmission $admission) {}

    public function skipReason(string $table, string $rowId): ?string
    {
        if ($table === 'msg_held_messages' || ! Str::isUuid($rowId)) {
            return null;
        }

        $this->admission->assertType($table);

        try {
            if ($this->hasLegalHold(attachableType: $table, attachableId: $rowId)) {
                return 'legal_hold';
            }

            if ($this->hasFinalizedAttachment(attachableType: $table, attachableId: $rowId)) {
                return 'journal_attachment';
            }
        } catch (RetentionHoldLookupFailed $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RetentionHoldLookupFailed(message: $exception->getMessage(), previous: $exception);
        }

        return null;
    }

    public function hasLegalHold(string $attachableType, string $attachableId): bool
    {
        $this->admission->assertType($attachableType);

        return DB::table('att_files')
            ->where('attachable_type', $attachableType)
            ->where('attachable_id', $attachableId)
            ->where('retention_hold_reason', 'legal_hold')
            ->exists();
    }

    public function hasFinalizedAttachment(string $attachableType, string $attachableId): bool
    {
        $this->admission->assertType($attachableType);

        if (! Schema::hasColumn('att_files', 'finalized_at')) {
            return false;
        }

        return DB::table('att_files')
            ->where('attachable_type', $attachableType)
            ->where('attachable_id', $attachableId)
            ->whereNotNull('finalized_at')
            ->exists();
    }
}
