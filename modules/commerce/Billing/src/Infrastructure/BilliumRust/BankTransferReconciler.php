<?php

declare(strict_types=1);

namespace Billing\Infrastructure\BilliumRust;

use Billium\Laravel\Wire\SignedTransport;
use DomainException;

/** Reconciles authenticated 1CClientBankExchange statements against Rust Billium /observations. */
final readonly class BankTransferReconciler
{
    public function __construct(
        private SignedTransport $transport,
        private EdufyBilliumRustConfig $config,
        private HostAuthorityCredentials $authority,
        private BankStatementImporter $importer = new BankStatementImporter,
    ) {}

    public function reconcile(string $sellerRef, string $accountRef, string $invoiceNumber, string $buyerInn, int $amountMinor, string $operationRef): bool
    {
        TransactionGuard::assertTx0();
        try {
            $statement = $this->authority->claims('bank-statement', [$this->config->installationRef, $sellerRef, $this->config->environment, $accountRef, $invoiceNumber]);
        } catch (DomainException) {
            return false;
        }
        $bytes = base64_decode((string) ($statement['contentBase64'] ?? ''), true);
        if ($bytes === false) {
            throw new DomainException('Invalid signed bank statement');
        }
        $matches = [];
        foreach ($this->importer->parse($bytes) as $row) {
            if ($row['ПолучательСчет'] !== ($statement['settlementAccountRef'] ?? '')
                || $row['ПлательщикИНН'] !== $buyerInn
                || ! preg_match('/(?<![\pL\pN-])'.preg_quote($invoiceNumber, '/').'(?![\pL\pN-])/u', (string) $row['НазначениеПлатежа'])
                || $row['amount_minor'] !== $amountMinor
                || ($statement['documentId'] ?? null) !== $row['documentId']) {
                continue;
            }
            $docHash = hash('sha256', CanonicalDigest::json([$row['documentId'], $row['ПлательщикИНН'], $row['amount_minor']]));
            $matches[$docHash] = $row;
        }
        if (count($matches) !== 1) {
            return false;
        }
        $docHash = (string) array_key_first($matches);
        $epoch = $this->config->authorityEpochFor($sellerRef);
        $commandKey = 'obs-bank-'.$docHash;
        $this->transport->request('observations', $sellerRef, $epoch, [
            'commandKey' => $commandKey,
            'provider' => 'bank_transfer',
            'external_payment_ref' => $operationRef,
            'observation_ref' => 'obs:bank_transfer:'.$docHash,
            'action' => 'execute',
            'outcome' => 'confirmed',
            'money' => ['currency' => 'RUB', 'minor' => (string) $amountMinor],
        ], $commandKey, $operationRef);

        return true;
    }
}
