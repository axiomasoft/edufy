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
use Edufy\Kernel\Tenancy\TenantContext;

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
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.console.runaidetectorscommand');
        $atomicHomework = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($atomicHomework, \AiCore\Infrastructure\Detectors\AtomicHomeworkMarkDetector::class);
        $crisisAwaitingConfirmation = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($crisisAwaitingConfirmation, \AiCore\Infrastructure\Detectors\CrisisAwaitingConfirmationDetector::class);
        $crisisWithoutNotification = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($crisisWithoutNotification, \AiCore\Infrastructure\Detectors\CrisisEventWithoutNotificationDetector::class);
        $duplicateActiveSubject = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($duplicateActiveSubject, \AiCore\Infrastructure\Detectors\DuplicateActiveSubjectDetector::class);
        $slotEquivalence = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($slotEquivalence, \AiCore\Infrastructure\Detectors\ActiveSlotEquivalenceDetector::class);
        $unconfirmedAttestation = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($unconfirmedAttestation, \AiCore\Infrastructure\Detectors\UnconfirmedDomainAttestationDetector::class);
        $awaitingConfirmationSweep = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($awaitingConfirmationSweep, \AiCore\Infrastructure\Detectors\AwaitingConfirmationSweepViolationDetector::class);
        $withdrawnSubjectRuns = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($withdrawnSubjectRuns, \AiCore\Infrastructure\Detectors\WithdrawnSubjectActiveRunDetector::class);
        $publishedWithoutEntitlement = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($publishedWithoutEntitlement, \AiCore\Infrastructure\Detectors\PublishedWithoutEntitlementDetector::class);
        $creditAccountXor = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($creditAccountXor, \AiCore\Infrastructure\Detectors\CreditAccountXorViolationDetector::class);
        $partialConsumeLedger = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($partialConsumeLedger, \AiCore\Infrastructure\Detectors\PartialConsumeLedgerDetector::class);
        $tenant = \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($tenant, \Edufy\Kernel\Tenancy\TenantContext::class);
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
