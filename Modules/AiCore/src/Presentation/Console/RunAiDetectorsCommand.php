<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Infrastructure\Detectors\ActiveSlotEquivalenceDetector;
use AiCore\Infrastructure\Detectors\AtomicHomeworkMarkDetector;
use AiCore\Infrastructure\Detectors\AwaitingConfirmationSweepViolationDetector;
use AiCore\Infrastructure\Detectors\CreditAccountXorViolationDetector;
use AiCore\Infrastructure\Detectors\CrisisAwaitingConfirmationDetector;
use AiCore\Infrastructure\Detectors\CrisisEventWithoutNotificationDetector;
use AiCore\Infrastructure\Detectors\DuplicateActiveSubjectDetector;
use AiCore\Infrastructure\Detectors\PartialConsumeLedgerDetector;
use AiCore\Infrastructure\Detectors\PublishedWithoutEntitlementDetector;
use AiCore\Infrastructure\Detectors\UnconfirmedDomainAttestationDetector;
use AiCore\Infrastructure\Detectors\WithdrawnSubjectActiveRunDetector;
use Illuminate\Console\Command;
use Platform\Contracts\TenantContext;

final class RunAiDetectorsCommand extends Command
{
    protected $signature = 'ai:detectors {--dry-run : Execute every detector and emit its findings without changing data}';

    protected $description = 'Find AiCore invariant violations across tasks, crisis events, and journal attestation pairs.';

    public function handle(
        AtomicHomeworkMarkDetector $atomicHomework,
        CrisisAwaitingConfirmationDetector $crisisAwaitingConfirmation,
        CrisisEventWithoutNotificationDetector $crisisWithoutNotification,
        DuplicateActiveSubjectDetector $duplicateActiveSubject,
        ActiveSlotEquivalenceDetector $slotEquivalence,
        UnconfirmedDomainAttestationDetector $unconfirmedAttestation,
        AwaitingConfirmationSweepViolationDetector $awaitingConfirmationSweep,
        WithdrawnSubjectActiveRunDetector $withdrawnSubjectRuns,
        PublishedWithoutEntitlementDetector $publishedWithoutEntitlement,
        CreditAccountXorViolationDetector $creditAccountXor,
        PartialConsumeLedgerDetector $partialConsumeLedger,
        TenantContext $tenant,
    ): int {
        $findings = $tenant->runPlatform(operation: fn (): array => [
            'atomic_homework_submissions' => $atomicHomework->submissionIds(),
            'atomic_homework_marks' => $atomicHomework->markIds(),
            'crisis_awaiting_confirmation' => $crisisAwaitingConfirmation->taskIds(),
            'crisis_without_notification' => $crisisWithoutNotification->eventIds(),
            'duplicate_active_subjects' => $duplicateActiveSubject->taskIds(),
            'slot_without_subject' => $slotEquivalence->taskIdsWithoutSubjectSlot(),
            'prescreen_holding_slot' => $slotEquivalence->prescreenTaskIdsHoldingSlot(),
            'unconfirmed_mark_attestations' => $unconfirmedAttestation->markIds(),
            'unconfirmed_submission_attestations' => $unconfirmedAttestation->submissionIds(),
            'awaiting_confirmation_swept' => $awaitingConfirmationSweep->taskIds(),
            'withdrawn_subject_active_runs' => $withdrawnSubjectRuns->taskIds(),
            'published_recommendations_without_entitlement' => $publishedWithoutEntitlement->recommendationIds(),
            'published_summaries_without_entitlement' => $publishedWithoutEntitlement->lessonSummaryIds(),
            'credit_account_xor_violations' => $creditAccountXor->taskIds(),
            'partial_consume_ledger' => $partialConsumeLedger->taskIds(),
        ]);

        $this->line(json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
