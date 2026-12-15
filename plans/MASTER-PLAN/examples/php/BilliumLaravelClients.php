<?php

declare(strict_types=1);

namespace Billium\Laravel\Contracts;

/**
 * Expanded `billium/laravel` client interfaces covering all 8 Billium-Rust modules,
 * multi-seller EnvelopeV2, pull-mode Host Tasks, and generic command-receipt lookup (S03 §2.3).
 *
 * Every mutating method returns `{receipt, journal_seq}` and accepts `commandKey` + `causationRef`.
 */

interface ReceivablesClient
{
    /** Single atomic Rust composite: recordObligation + createInvoice + issueInvoice in ONE PG tx! */
    public function issueInvoiceForObligation(string $sellerRef, int $authorityEpoch, string $commandKey, string $causationRef, array $input): array;
    public function declareSettlementIntent(string $sellerRef, int $authorityEpoch, string $commandKey, string $causationRef, array $input): array;
    public function adjustObligation(string $sellerRef, int $authorityEpoch, string $commandKey, string $causationRef, array $input): array;
    public function issueCreditNote(string $sellerRef, int $authorityEpoch, string $commandKey, string $causationRef, array $input): array;
    public function reverseAllocation(string $sellerRef, int $authorityEpoch, string $commandKey, string $causationRef, array $input): array;
}

interface ReceiptRecoveryClient
{
    /** Generic lookup for ANY command class by commandKey (mandatory for timeout unknown recovery). */
    public function findCommandReceipt(string $sellerRef, string $commandKey): ?array;

    /** Reverse sweep by Commerce acquisition_id / relay window id after DB restore. */
    public function listByCausation(string $sellerRef, string $causationRef): array;

    /** Read-only verification of migrated 39cf0ef4 opaque receipt under `2027-01-legacy-39cf0ef4`. */
    public function verifyLegacyReceipt(string $sellerRef, string $opaqueDigest): ?array;
}

interface ExecutionTaskClient
{
    public function admitPaymentExecution(string $sellerRef, int $authorityEpoch, string $commandKey, string $causationRef, array $input): array;
    public function paymentStatusLive(string $sellerRef, string $paymentRef, ?string $sourceAuthority = null): array;

    /** Pull-mode Host SPI tasks (dedicated PHP queue workers only — NEVER called inside FPM web requests!). */
    public function leaseHostTasks(string $sellerRef, array $kinds, int $maxTasks, int $leaseTtlSeconds): array;
    public function heartbeatHostTask(string $sellerRef, string $taskId, string $leaseToken): array;
    public function completeHostTask(string $sellerRef, string $taskId, string $leaseToken, array $result): array;
}

interface UsageClient
{
    public function registerMetric(string $sellerRef, int $authorityEpoch, string $commandKey, array $metric): array;
    public function ingestUsageFacts(string $sellerRef, int $authorityEpoch, string $commandKey, string $causationRef, array $factsV2): array;
    public function correctUsageFact(string $sellerRef, int $authorityEpoch, string $commandKey, array $correction): array;
    public function closeUsageWindow(string $sellerRef, int $authorityEpoch, string $commandKey, array $window): array;
    public function freezeWindowAggregate(string $sellerRef, int $authorityEpoch, string $commandKey, string $windowRef): array;
}

interface EventFeedClient
{
    /** Pull gapless per-seller domain events (invoice.issued, credit_note.issued, payment.outcome, allocation.applied, discrepancy.recorded). */
    public function pullDomainEvents(string $sellerRef, int $afterSeq, int $limit = 100): array;
}
