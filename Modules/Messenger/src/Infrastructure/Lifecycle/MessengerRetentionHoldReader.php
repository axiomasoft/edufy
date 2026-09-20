<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Lifecycle;

use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Moderation\Contracts\ActiveComplaintReader;
use Platform\Contracts\RetentionHoldLookupFailed;
use Platform\Contracts\RetentionHoldReader;
use Throwable;

final readonly class MessengerRetentionHoldReader implements RetentionHoldReader
{
    public function __construct(private ActiveComplaintReader $complaints) {}

    public function skipReason(string $table, string $rowId): ?string
    {
        try {
            $reportId = $this->linkedReportId(table: $table, rowId: $rowId);
            if ($reportId !== null && $this->complaints->isActive(reportId: $reportId)) {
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
        $reportId = match ($table) {
            'msg_held_messages' => HeldMessage::query()->whereKey($rowId)->value('report_id'),
            'msg_moderation_records' => ModerationRecord::query()->whereKey($rowId)->value('report_id'),
            default => null,
        };

        return is_string($reportId) ? $reportId : null;
    }
}
