<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use UnexpectedValueException;

/** Proof for a single-debt checkout. All inputs are read via the signed, seller-scoped client. */
final readonly class AllocationCompensation
{
    /** @param array<string,mixed> $reverseInput @param array<string,mixed> $creditInput */
    private function __construct(
        public string $entry,
        public array $reverseInput,
        public array $creditInput,
        public bool $reversed,
        public bool $credited,
        private string $seller,
        private int $position,
    ) {}

    /**
     * @param  array<string,mixed>  $replay
     * @param  list<array<string,mixed>>  $history
     * @param  ?array<string,mixed>  $reversal
     * @param  ?array<string,mixed>  $credit
     */
    public static function recover(
        string $seller, string $acquisition, ?string $invoice, array $replay, array $history,
        ?array $reversal, ?array $credit,
    ): ?self {
        $allocation = $listedReversal = $listedCredit = null;
        foreach ($history as $row) {
            if (! is_array($row)) {
                throw new UnexpectedValueException('Invalid Billium journal row');
            }
            $receipt = $row['result']['receipt'] ?? [];
            $command = $row['commandClass'] ?? null;
            $operation = $receipt['operation'] ?? null;
            if ($command === 'reverseAllocation' || $operation === 'reverseAllocation' || isset($receipt['originalEntryRef'])) {
                self::require($listedReversal === null);
                $listedReversal = $row;
            } elseif ($command === 'allocate' || $operation === 'allocate' || isset($receipt['allocationRef'])) {
                self::require($allocation === null);
                $allocation = $row;
            } elseif ($command === 'issueCreditNote') {
                self::require($listedCredit === null);
                $listedCredit = $row;
            }
        }

        $intent = $replay['compensation_intent'] ?? [];
        if ($allocation === null) {
            self::require($listedReversal === null && $reversal === null
                && ! isset($intent['allocation_ref']) && ! ($intent['allocation_required'] ?? false));

            return null;
        }
        self::require(($replay['acquisition_id'] ?? null) === $acquisition
            && ($replay['seller_ref'] ?? null) === $seller
            && $invoice !== null && ($replay['invoice_ref'] ?? null) === $invoice);
        $seq = self::journal($allocation, 'allocate', $seller, $acquisition);
        $receipt = $allocation['result']['receipt'];
        $entry = $receipt['allocationRef'] ?? null;
        self::require(is_string($entry) && trim($entry) !== '' && strlen($entry) <= 240
            && ! str_contains($entry, "\0") && ($intent['allocation_ref'] ?? $entry) === $entry);
        $creditInput = BilliumRustPaymentFacade::buildIssueCreditNoteInput($replay, $invoice);
        $creditInput['mode'] = 'open_only';
        $reverseInput = BilliumRustPaymentFacade::buildReverseAllocationInput($replay, $entry);
        self::require(($receipt['billingAccountRef'] ?? null) === $reverseInput['billingAccountRef']
            && ($receipt['invoiceRef'] ?? null) === $invoice
            && ($receipt['obligationRef'] ?? null) === $creditInput['lines'][0]['obligationRef']
            && self::sameReference($receipt['businessIntentRef'] ?? null, $replay['intent_ref'] ?? null)
            && self::sameReference($receipt['operationRef'] ?? null, $replay['payment_ref'] ?? null)
            && ($receipt['money']['minor'] ?? null) === $creditInput['lines'][0]['money']['minor']
            && ($receipt['money']['currency'] ?? null) === $creditInput['lines'][0]['money']['currency']
            && ($receipt['cause'] ?? null) === 'settlement_intent'
            && ($receipt['source']['kind'] ?? null) === 'payment'
            && self::sameReference($receipt['source']['sourceAuthority'] ?? null, $replay['provider'] ?? null)
            && is_string($receipt['source']['operationRef'] ?? null)
            && trim($receipt['source']['operationRef']) !== ''
            && ($replay['verified_dispatch']['external_payment_ref'] ?? $receipt['source']['operationRef']) === $receipt['source']['operationRef']);

        // A keyed lookup and the subsequent causation read must agree before moving on.
        self::require($reversal === $listedReversal && $credit === $listedCredit);
        if ($reversal !== null) {
            $key = BilliumRustPaymentFacade::commandKey($acquisition, BilliumRustPaymentFacade::STEP_COMPENSATE_REVERSE_ALLOCATION);
            self::require(($reversal['commandKey'] ?? null) === $key
                && self::journal($reversal, 'reverseAllocation', $seller, $acquisition) > $seq);
            self::matchInput($reversal['result']['receipt'], $reverseInput);
            $seq = (int) $reversal['journal_seq'];
        }
        if ($credit !== null) {
            $key = BilliumRustPaymentFacade::commandKey($acquisition, BilliumRustPaymentFacade::STEP_COMPENSATE_CREDIT_NOTE);
            self::require($reversal !== null && ($credit['commandKey'] ?? null) === $key
                && self::journal($credit, 'issueCreditNote', $seller, $acquisition) > $seq);
            self::matchInput($credit['result']['receipt'], $creditInput);
        }

        return new self($entry, $reverseInput, $creditInput, $reversal !== null, $credit !== null, $seller, $seq);
    }

    /** @param array<string,mixed> $reply */
    public function confirmReversal(array $reply): int
    {
        $seq = self::result($reply, 'reverseAllocation', $this->seller);
        self::require($seq > $this->position);
        self::matchInput($reply['receipt'], $this->reverseInput);

        return $seq;
    }

    /** @param array<string,mixed> $reply */
    public function confirmCredit(array $reply, ?int $reversalSeq): int
    {
        $seq = self::result($reply, 'issueCreditNote', $this->seller);
        self::require($seq > ($reversalSeq ?? $this->position));
        self::matchInput($reply['receipt'], $this->creditInput);

        return $seq;
    }

    /** @param array<string,mixed> $row */
    private static function journal(array $row, string $operation, string $seller, string $acquisition): int
    {
        self::require(($row['seller_ref'] ?? null) === $seller && ($row['causationRef'] ?? null) === $acquisition
            && ($row['commandClass'] ?? null) === $operation && ($row['hashProfile'] ?? null) === '2027-01'
            && is_string($row['commandKey'] ?? null) && trim($row['commandKey']) !== ''
            && is_array($row['result'] ?? null)
            && ($row['journal_seq'] ?? null) === ($row['result']['journal_seq'] ?? null));

        return self::result($row['result'], $operation, $seller);
    }

    /** @param array<string,mixed> $result */
    private static function result(array $result, string $operation, string $seller): int
    {
        $seq = $result['journal_seq'] ?? null;
        self::require(is_string($seq) && (string) (int) $seq === $seq && (int) $seq > 0
            && ($result['seller_ref'] ?? null) === $seller
            && ($result['receipt']['operation'] ?? null) === $operation);

        return (int) $seq;
    }

    /** @param array<string,mixed> $receipt @param array<string,mixed> $input */
    private static function matchInput(array $receipt, array $input): void
    {
        $submitted = array_intersect_key($receipt, $input);
        self::require(CanonicalDigest::json($submitted) === CanonicalDigest::json($input));
    }

    private static function sameReference(mixed $actual, mixed $expected): bool
    {
        return is_string($actual) && trim($actual) !== '' && $actual === $expected;
    }

    private static function require(bool $valid): void
    {
        if (! $valid) {
            throw new UnexpectedValueException('Unconfirmed Billium allocation or compensation');
        }
    }
}
