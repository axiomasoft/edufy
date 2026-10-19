<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Infrastructure\Composition\OwnerAdmission;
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
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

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
        OwnerAdmission::require('commerce.console.runbillingdetectorscommand');
        $balanceMismatch = OwnerAdmission::resolve($balanceMismatch, AccountBalanceMismatchDetector::class);
        $unconsumedCompleted = OwnerAdmission::resolve($unconsumedCompleted, UnconsumedCompletedTaskDetector::class);
        $orphanConsume = OwnerAdmission::resolve($orphanConsume, OrphanConsumeEntryDetector::class);
        $terminalFailureConsume = OwnerAdmission::resolve($terminalFailureConsume, TerminalFailureWithConsumeDetector::class);
        $consumeWithoutReference = OwnerAdmission::resolve($consumeWithoutReference, ConsumeWithoutReferenceDetector::class);
        $grantExpiryOverburn = OwnerAdmission::resolve($grantExpiryOverburn, GrantExpiryOverburnDetector::class);
        $duplicatePlanGrant = OwnerAdmission::resolve($duplicatePlanGrant, DuplicatePlanGrantDetector::class);
        $issuedPurchaseWhenPrepaid = OwnerAdmission::resolve($issuedPurchaseWhenPrepaid, IssuedPurchaseWhenPrepaidDetector::class);
        $manualEntryViolation = OwnerAdmission::resolve($manualEntryViolation, ManualEntryViolationDetector::class);
        $chainBreak = OwnerAdmission::resolve($chainBreak, ChainBreakDetector::class);
        $refundedWithoutLedger = OwnerAdmission::resolve($refundedWithoutLedger, RefundedPaymentWithoutLedgerDetector::class);
        $duplicateWebhook = OwnerAdmission::resolve($duplicateWebhook, DuplicateWebhookInboxDetector::class);
        $equationCWaiver = OwnerAdmission::resolve($equationCWaiver, EquationCWaiverDetector::class);
        $b2cExposure = OwnerAdmission::resolve($b2cExposure, B2cBillingHolderExposureDetector::class);
        $tenant = OwnerAdmission::resolve($tenant, TenantContext::class);
        $findings = $tenant->runFor(TenantKey::platform(), operation: fn (): array => [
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
