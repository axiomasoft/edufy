<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Infrastructure\Detectors\AccountBalanceMismatchDetector;
use Billing\Infrastructure\Detectors\B2cBillingHolderExposureDetector;
use Billing\Infrastructure\Detectors\ChainBreakDetector;
use Billing\Infrastructure\Detectors\ConsumeWithoutReferenceDetector;
use Billing\Infrastructure\Detectors\DuplicatePlanGrantDetector;
use Billing\Infrastructure\Detectors\DuplicateWebhookInboxDetector;
use Billing\Infrastructure\Detectors\EquationCWaiverDetector;
use Billing\Infrastructure\Detectors\GrantExpiryOverburnDetector;
use Billing\Infrastructure\Detectors\IssuedPurchaseWhenPrepaidDetector;
use Billing\Infrastructure\Detectors\ManualEntryViolationDetector;
use Billing\Infrastructure\Detectors\OrphanConsumeEntryDetector;
use Billing\Infrastructure\Detectors\RefundedPaymentWithoutLedgerDetector;
use Billing\Infrastructure\Detectors\TerminalFailureWithConsumeDetector;
use Billing\Infrastructure\Detectors\UnconsumedCompletedTaskDetector;
use Illuminate\Console\Command;
use Edufy\Kernel\Tenancy\TenantContext;

final class RunBillingDetectorsCommand extends Command
{
    protected $signature = 'billing:detectors {--dry-run : Execute every detector and emit its findings without changing data}';

    protected $description = 'Find Billing invariant violations across ledger, payments, and grants.';

    public function handle(
        AccountBalanceMismatchDetector|false|null $balanceMismatch = null,
        UnconsumedCompletedTaskDetector|false|null $unconsumedCompleted = null,
        OrphanConsumeEntryDetector|false|null $orphanConsume = null,
        TerminalFailureWithConsumeDetector|false|null $terminalFailureConsume = null,
        ConsumeWithoutReferenceDetector|false|null $consumeWithoutReference = null,
        GrantExpiryOverburnDetector|false|null $grantExpiryOverburn = null,
        DuplicatePlanGrantDetector|false|null $duplicatePlanGrant = null,
        IssuedPurchaseWhenPrepaidDetector|false|null $issuedPurchaseWhenPrepaid = null,
        ManualEntryViolationDetector|false|null $manualEntryViolation = null,
        ChainBreakDetector|false|null $chainBreak = null,
        RefundedPaymentWithoutLedgerDetector|false|null $refundedWithoutLedger = null,
        DuplicateWebhookInboxDetector|false|null $duplicateWebhook = null,
        EquationCWaiverDetector|false|null $equationCWaiver = null,
        B2cBillingHolderExposureDetector|false|null $b2cExposure = null,
        TenantContext|false|null $tenant = null,
    ): int {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.console.runbillingdetectorscommand');
        $balanceMismatch = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($balanceMismatch, \Billing\Infrastructure\Detectors\AccountBalanceMismatchDetector::class);
        $unconsumedCompleted = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($unconsumedCompleted, \Billing\Infrastructure\Detectors\UnconsumedCompletedTaskDetector::class);
        $orphanConsume = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($orphanConsume, \Billing\Infrastructure\Detectors\OrphanConsumeEntryDetector::class);
        $terminalFailureConsume = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($terminalFailureConsume, \Billing\Infrastructure\Detectors\TerminalFailureWithConsumeDetector::class);
        $consumeWithoutReference = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($consumeWithoutReference, \Billing\Infrastructure\Detectors\ConsumeWithoutReferenceDetector::class);
        $grantExpiryOverburn = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($grantExpiryOverburn, \Billing\Infrastructure\Detectors\GrantExpiryOverburnDetector::class);
        $duplicatePlanGrant = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($duplicatePlanGrant, \Billing\Infrastructure\Detectors\DuplicatePlanGrantDetector::class);
        $issuedPurchaseWhenPrepaid = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($issuedPurchaseWhenPrepaid, \Billing\Infrastructure\Detectors\IssuedPurchaseWhenPrepaidDetector::class);
        $manualEntryViolation = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($manualEntryViolation, \Billing\Infrastructure\Detectors\ManualEntryViolationDetector::class);
        $chainBreak = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($chainBreak, \Billing\Infrastructure\Detectors\ChainBreakDetector::class);
        $refundedWithoutLedger = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($refundedWithoutLedger, \Billing\Infrastructure\Detectors\RefundedPaymentWithoutLedgerDetector::class);
        $duplicateWebhook = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($duplicateWebhook, \Billing\Infrastructure\Detectors\DuplicateWebhookInboxDetector::class);
        $equationCWaiver = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($equationCWaiver, \Billing\Infrastructure\Detectors\EquationCWaiverDetector::class);
        $b2cExposure = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($b2cExposure, \Billing\Infrastructure\Detectors\B2cBillingHolderExposureDetector::class);
        $tenant = \Billing\Infrastructure\Composition\OwnerAdmission::resolve($tenant, \Edufy\Kernel\Tenancy\TenantContext::class);
        $findings = $tenant->runPlatform(operation: fn (): array => [
            'account_balance_mismatch' => $balanceMismatch->accountIds(),
            'unconsumed_completed_tasks' => $unconsumedCompleted->taskIds(),
            'orphan_consume_entries' => $orphanConsume->entryIds(),
            'terminal_failure_with_consume' => $terminalFailureConsume->taskIds(),
            'consume_without_reference' => $consumeWithoutReference->entryIds(),
            'grant_expiry_overburn' => $grantExpiryOverburn->entryIds(),
            'duplicate_plan_grants' => $duplicatePlanGrant->entryIds(),
            'issued_purchase_when_prepaid' => $issuedPurchaseWhenPrepaid->invoiceIds(),
            'manual_entry_violations' => $manualEntryViolation->entryIds(),
            'chain_breaks' => $chainBreak->accountIds(),
            'refunded_payments_without_ledger' => $refundedWithoutLedger->paymentIds(),
            'duplicate_webhook_inbox' => $duplicateWebhook->webhookIds(),
            'equation_c_waiver' => $equationCWaiver->deviationIds(),
            'b2c_billing_holder_exposure' => $b2cExposure->accountIds(),
        ]);

        $this->line(json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
