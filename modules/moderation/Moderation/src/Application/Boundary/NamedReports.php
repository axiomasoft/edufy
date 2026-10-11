<?php

declare(strict_types=1);

namespace Moderation\Application\Boundary;

use Illuminate\Support\Facades\DB;
use Moderation\Application\Processes\SanctionsProcessHandler;
use Moderation\Domain\Enums\ReportReason;
use Moderation\Domain\Enums\ReportResolution;
use Moderation\Domain\Enums\ReportStatus;
use Moderation\Domain\Models\Report;
use Moderation\Domain\Models\ReportableType;

/**
 * C5.1 named, idempotent report commands and owner readers. A cascade that repeats the same caller fact (same
 * source key) gets the report it already opened; the local report, its outbox event and the source key commit in
 * one transaction.
 */
final readonly class NamedReports
{
    public function __construct(private SanctionsProcessHandler $reports) {}

    /**
     * reports.submit: a canonical reporter (Identity principal) reports a product object by type, id and content hash.
     *
     * @param  array{subject_type: string, subject_id: string, content_hash: string, reason_code: string, comment?: string|null}  $payload
     */
    public function submit(string $caller, ?string $schoolId, string $reporterId, array $payload): string
    {
        $type = ReportableType::query()->where('type', $payload['subject_type'])->where('is_active', true)->first();
        if ($type === null) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/payload/subject_type', 'Unknown or inactive reportable type.');
        }
        $reason = ReportReason::tryFrom($payload['reason_code']);
        if ($reason === null) {
            throw new BoundaryRejected(BoundaryRejected::INVALID, '/payload/reason_code', 'Unknown report reason.');
        }
        $key = 'submit:'.hash('sha256', implode('|', [$caller, $schoolId ?? '-', $payload['subject_type'], $payload['subject_id'], $payload['content_hash'], $reporterId]));

        return $this->once($key, fn (): string => $this->handler()->reportAction(payload: [
            'school_id' => $schoolId,
            'reportable_type' => $payload['subject_type'],
            'reportable_id' => $payload['subject_id'],
            'reason' => $reason->value,
            'comment' => $payload['comment'] ?? null,
        ], actorId: $reporterId));
    }

    /** held_message_reports.open: the Messenger owner opens one report per held message (delivery key). */
    public function openHeldMessage(?string $schoolId, string $senderId, string $heldMessageKey): string
    {
        $key = 'held_message:'.hash('sha256', implode('|', [$schoolId ?? '-', $senderId, $heldMessageKey]));

        return $this->once($key, fn (): string => Report::query()->create([
            'school_id' => $schoolId,
            'reporter_id' => $senderId,
            'reportable_type' => 'users',
            'reportable_id' => $senderId,
            'reason' => ReportReason::Inappropriate,
            'status' => ReportStatus::Open,
        ])->id);
    }

    public function hasOpenReport(string $reportableType, string $reportableId): bool
    {

        return Report::query()
            ->where('reportable_type', $reportableType)
            ->where('reportable_id', $reportableId)
            ->whereIn('status', [ReportStatus::Open->value, ReportStatus::InReview->value])
            ->exists();
    }

    /** Legacy ListingPublicationGuard semantics kept: in review, or resolved with a resolution other than none. */
    public function hasConfirmedViolation(string $reportableType, string $reportableId): bool
    {
        $reports = fn () => Report::query()->where('reportable_type', $reportableType)->where('reportable_id', $reportableId);

        return $reports()->where('status', ReportStatus::InReview->value)->exists()
            || $reports()->where('status', ReportStatus::Resolved->value)->whereNotNull('resolution')->where('resolution', '!=', ReportResolution::None->value)->exists();
    }

    /** @param callable(): string $open */
    private function once(string $key, callable $open): string
    {
        return DB::transaction(function () use ($key, $open): string {
            $existing = Report::query()->where('source_key', $key)->value('id');
            if (is_string($existing)) {
                return $existing;
            }
            $id = $open();
            Report::query()->whereKey($id)->update(['source_key' => $key]);

            return $id;
        });
    }

    private function handler(): SanctionsProcessHandler
    {
        return $this->reports;
    }
}
