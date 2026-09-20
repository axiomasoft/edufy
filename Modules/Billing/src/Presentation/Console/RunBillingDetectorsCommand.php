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
use Platform\Contracts\TenantContext;

final class RunBillingDetectorsCommand extends Command
{
    protected $signature = 'billing:detectors {--dry-run : Execute every detector and emit its findings without changing data}';

    protected $description = 'Find Billing invariant violations across ledger, payments, and grants.';

    public function handle(
        AccountBalanceMismatchDetector $balanceMismatch,
        UnconsumedCompletedTaskDetector $unconsumedCompleted,
        OrphanConsumeEntryDetector $orphanConsume,
        TerminalFailureWithConsumeDetector $terminalFailureConsume,
        ConsumeWithoutReferenceDetector $consumeWithoutReference,
        GrantExpiryOverburnDetector $grantExpiryOverburn,
        DuplicatePlanGrantDetector $duplicatePlanGrant,
        IssuedPurchaseWhenPrepaidDetector $issuedPurchaseWhenPrepaid,
        ManualEntryViolationDetector $manualEntryViolation,
        ChainBreakDetector $chainBreak,
        RefundedPaymentWithoutLedgerDetector $refundedWithoutLedger,
        DuplicateWebhookInboxDetector $duplicateWebhook,
        EquationCWaiverDetector $equationCWaiver,
        B2cBillingHolderExposureDetector $b2cExposure,
        TenantContext $tenant,
    ): int {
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
