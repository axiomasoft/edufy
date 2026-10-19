<?php

declare(strict_types=1);

namespace AiCore\Presentation\Console;

use AiCore\Infrastructure\Composition\OwnerAdmission;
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
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class RunAiDetectorsCommand extends Command
{
    protected $signature = 'ai:detectors {--dry-run : Execute every detector and emit its findings without changing data}';

    protected $description = 'Find AiCore invariant violations across tasks, crisis events, and journal attestation pairs.';

    public function handle(
        AtomicHomeworkMarkDetector|false|null $atomicHomework = null,
        CrisisAwaitingConfirmationDetector|false|null $crisisAwaitingConfirmation = null,
        CrisisEventWithoutNotificationDetector|false|null $crisisWithoutNotification = null,
        DuplicateActiveSubjectDetector|false|null $duplicateActiveSubject = null,
        ActiveSlotEquivalenceDetector|false|null $slotEquivalence = null,
        UnconfirmedDomainAttestationDetector|false|null $unconfirmedAttestation = null,
        AwaitingConfirmationSweepViolationDetector|false|null $awaitingConfirmationSweep = null,
        WithdrawnSubjectActiveRunDetector|false|null $withdrawnSubjectRuns = null,
        PublishedWithoutEntitlementDetector|false|null $publishedWithoutEntitlement = null,
        CreditAccountXorViolationDetector|false|null $creditAccountXor = null,
        PartialConsumeLedgerDetector|false|null $partialConsumeLedger = null,
        TenantContext|false|null $tenant = null,
    ): int {
        OwnerAdmission::require('ai.console.runaidetectorscommand');
        $atomicHomework = OwnerAdmission::resolve($atomicHomework, AtomicHomeworkMarkDetector::class);
        $crisisAwaitingConfirmation = OwnerAdmission::resolve($crisisAwaitingConfirmation, CrisisAwaitingConfirmationDetector::class);
        $crisisWithoutNotification = OwnerAdmission::resolve($crisisWithoutNotification, CrisisEventWithoutNotificationDetector::class);
        $duplicateActiveSubject = OwnerAdmission::resolve($duplicateActiveSubject, DuplicateActiveSubjectDetector::class);
        $slotEquivalence = OwnerAdmission::resolve($slotEquivalence, ActiveSlotEquivalenceDetector::class);
        $unconfirmedAttestation = OwnerAdmission::resolve($unconfirmedAttestation, UnconfirmedDomainAttestationDetector::class);
        $awaitingConfirmationSweep = OwnerAdmission::resolve($awaitingConfirmationSweep, AwaitingConfirmationSweepViolationDetector::class);
        $withdrawnSubjectRuns = OwnerAdmission::resolve($withdrawnSubjectRuns, WithdrawnSubjectActiveRunDetector::class);
        $publishedWithoutEntitlement = OwnerAdmission::resolve($publishedWithoutEntitlement, PublishedWithoutEntitlementDetector::class);
        $creditAccountXor = OwnerAdmission::resolve($creditAccountXor, CreditAccountXorViolationDetector::class);
        $partialConsumeLedger = OwnerAdmission::resolve($partialConsumeLedger, PartialConsumeLedgerDetector::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        $findings = $tenant->runFor(TenantKey::platform(), operation: fn (): array => [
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
