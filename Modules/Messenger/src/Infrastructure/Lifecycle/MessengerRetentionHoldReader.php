<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Illuminate\Support\Facades\DB;
use Moderation\Contracts\ActiveComplaintReader;
use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;
use Edufy\Kernel\Lifecycle\RetentionHoldReader;
use Throwable;

final readonly class MessengerRetentionHoldReader implements RetentionHoldReader
{
    public function __construct(private ActiveComplaintReader|false|null $complaints = null) {}

    public function skipReason(string $table, string $rowId): ?string
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.lifecycle.messengerretentionholdreader.skipReason');
        try {
            $reportId = $this->linkedReportId(table: $table, rowId: $rowId);
            if ($reportId !== null && \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->complaints, \Moderation\Contracts\ActiveComplaintReader::class)->isActive(reportId: $reportId)) {
                return 'active_complaint';
            }
        } catch (RetentionHoldLookupFailed $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RetentionHoldLookupFailed(message: $exception->getMessage(), previous: $exception);
        }

        return null;
    }

    private function linkedReportId(string $table, string $rowId): ?string
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.infrastructure.lifecycle.messengerretentionholdreader.linkedReportId');
        $reportId = match ($table) {
            'msg_held_messages' => DB::table('msg_held_messages')->where('id', $rowId)->value('report_id'),
            'msg_moderation_records' => DB::table('msg_moderation_records')->where('id', $rowId)->value('report_id'),
            default => null,
        };

        return is_string($reportId) ? $reportId : null;
    }
}
