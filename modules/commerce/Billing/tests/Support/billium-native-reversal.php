<?php

declare(strict_types=1);

// Run with a fresh local Billium dynamic seller and synthetic signing keys only.
// php billium-native-reversal.php ORIGIN SELLER SERVER_PUBLIC_HEX CLIENT_SEED_HEX TENANT INSTALLATION test [confirmed|pending|early|external]
use Billing\Infrastructure\BilliumRust\AcquisitionSagaReconciler;
use Billing\Infrastructure\BilliumRust\BilliumProjectionConsumer;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade as Facade;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Tests\Support\BilliumProjectionFixture;
use Billium\Laravel\EventFeedClient;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Billium\Laravel\Wire\SignedTransport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require dirname(__DIR__, 5).'/apps/commerce/vendor/autoload.php';
require_once __DIR__.'/BilliumProjectionFixture.php';

function checkStep(bool $ok, string $step): void
{
    if (! $ok) {
        throw new RuntimeException("Unexpected Billium result at {$step}");
    }
}

checkStep(PHP_SAPI === 'cli' && in_array($argc, [8, 9], true), 'arguments');
[, $origin, $seller, $publicKey, $clientSeed, $tenant, $installation, $environment] = $argv;
$flow = $argv[8] ?? 'confirmed';
checkStep(in_array($flow, ['confirmed', 'pending', 'early', 'external'], true), 'payment flow');
checkStep(preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~', $origin) === 1 && $environment === 'test', 'local test listener');

$reverseRequests = 0;
$lost = false;
$http = new Factory;
$http->globalMiddleware(static function (callable $handler) use (&$reverseRequests, &$lost) {
    return static function (RequestInterface $request, array $options) use ($handler, &$reverseRequests, &$lost) {
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $request->getBody()->rewind();
        if (($body['command']['operation'] ?? null) !== 'reverseAllocation') {
            return $handler($request, $options);
        }
        checkStep(++$reverseRequests === 1, 'no second reversal');

        return $handler($request, $options)->then(static function (ResponseInterface $response) use (&$lost) {
            checkStep($response->getStatusCode() === 200, 'commit reversal');
            $lost = true;
            throw new ConnectionException('Simulated disconnect after commit');
        });
    };
});
$transport = new SignedTransport($http, $origin, 'host', $clientSeed, 'server', $publicKey, [
    'tenant' => $tenant, 'installation_ref' => $installation, 'environment' => $environment,
]);
$ledger = new ReceivablesClient($transport);
$tasks = new ExecutionTaskClient($transport);
$journal = new ReceiptRecoveryClient($transport);
$payment = 'pay-demo';
$id = Facade::acquisitionIdFor($seller, $payment);
$replay = [
    'acquisition_id' => $id, 'seller_ref' => $seller, 'payment_ref' => $payment, 'legal_document_ref' => 'doc:demo',
    'customer_ref' => 'buyer:demo', 'component_ref' => 'course:demo', 'order_ref' => 'order:demo',
    'invoice_ref' => Facade::invoiceRefFor($payment), 'obligation_ref' => Facade::obligationRefFor($payment),
    'billing_account_ref' => 'account:demo', 'intent_ref' => Facade::intentRefFor($payment),
    'provider' => 'test-payments', 'execution_id' => Facade::executionIdFor($id, $payment),
    'amount_minor' => 1200, 'currency' => 'RUB', 'tax_minor' => 0,
    'terms_digest' => 'sha256:'.hash('sha256', 'synthetic course terms'),
];
$invoice = $ledger->issueInvoiceForObligation($seller, 1, Facade::commandKey($id, Facade::STEP_INVOICE), $id,
    Facade::buildIssueInvoiceForObligationInput($replay));
checkStep(Facade::extractInvoiceRef($invoice) === $replay['invoice_ref'], 'issue invoice');
$ledger->declareSettlementIntent($seller, 1, Facade::commandKey($id, Facade::STEP_INTENT), $id,
    Facade::buildDeclareSettlementIntentInput($replay));
$dispatch = $tasks->admitPaymentExecution($seller, 1, Facade::commandKey($id, Facade::STEP_ADMIT), $id,
    Facade::buildAdmitPaymentExecutionInput($replay));
$task = $tasks->leaseHostTasks($seller, ['dispatch_payment'], 1, 30, 1)['tasks'][0];
checkStep($task['task_id'] === $dispatch['task_id'] && $task['causation_ref'] === $id, 'lease');
[$db, $reader] = BilliumProjectionFixture::connections();
$db->table('commerce.bil_acquisitions')->insert([
    'acquisition_id' => $id, 'seller_ref' => $seller, 'payment_ref' => $payment, 'state' => 'dispatched',
    'invoice_ref' => $replay['invoice_ref'], 'acquisition_kind' => Facade::KIND_ACQUIRING,
    'shadow_only' => false, 'authority_epoch' => 1, 'replay_payload' => json_encode($replay, JSON_THROW_ON_ERROR),
    'min_required_seq' => $dispatch['journal_seq'],
]);
$config = new EdufyBilliumRustConfig(tenant: $tenant, installationRef: $installation, environment: $environment,
    sellerEpochs: [$seller => 1]);
$feed = new EventFeedClient($transport);
$projection = new BilliumProjectionConsumer($db, $config,
    static fn (string $seller, int $after, int $limit) => $feed->pullDomainEvents($seller, $after, 1, $limit));
$facade = new Facade($ledger, $tasks, $journal, $config, db: $reader,
    sellerResolver: static fn () => ['seller_ref' => $seller, 'authority_epoch' => 1]);
$confirm = static function () use ($transport, $seller, $payment, $replay, $flow): void {
    $key = 'obs-synthetic-confirmed';
    $evidence = [
        'commandKey' => $key, 'provider' => $replay['provider'],
        'external_payment_ref' => 'synthetic-charge', 'observation_ref' => 'obs:synthetic:confirmed',
        'action' => 'execute', 'outcome' => 'confirmed', 'money' => ['currency' => 'RUB', 'minor' => '1200'],
    ];
    if ($flow !== 'external') {
        $evidence['operation_ref'] = $payment;
    }
    $transport->request('observations', $seller, 1, $evidence, $key, $flow === 'external' ? 'bank-import' : $payment);
};
if ($flow === 'early' || $flow === 'external') {
    $confirm();
}
if ($flow === 'external') {
    $projection->consume($seller);
    $raw = $db->table('carrier_outbox')->where('name', 'billing.payment.outcome')->soleValue('payload');
    $unbound = json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['payload'];
    checkStep($unbound['externalPaymentRef'] === 'synthetic-charge' && ! array_key_exists('operationRef', $unbound)
        && $db->table('commerce.bil_payment_reconcile_projections')->count() === 0, 'unbound external evidence');
    checkStep($facade->findPaymentByReference($payment)?->status === 'pending', 'await verified order binding');
}
$completed = $tasks->completeHostTask($seller, $task['task_id'], $task['lease_token'], [
    'provider' => $replay['provider'], 'execution_id' => $replay['execution_id'],
    'external_payment_ref' => 'synthetic-charge', 'provider_status' => $flow === 'confirmed' ? 'succeeded' : 'pending',
    'action' => 'execute', 'outcome' => $flow === 'confirmed' ? 'confirmed' : 'pending', 'confirmation_url' => null,
    'money' => ['currency' => 'RUB', 'minor' => '1200'],
], 1, Facade::commandKey($task['task_id'], 'complete_host_task'), $task['causation_ref']);
if ($flow === 'confirmed') {
    checkStep($completed['corroborated'] === false && $completed['payment_journal_seq'] === $completed['journal_seq'], 'payment proof');
}
$db->table('commerce.bil_acquisitions')->update(['min_required_seq' => $completed['journal_seq']]);
if ($flow === 'pending') {
    $projection->consume($seller);
    checkStep($facade->findPaymentByReference($payment)?->status === 'pending', 'await final observation');
    $confirm();
}
$projection->consume($seller);
$status = $facade->findPaymentByReference($payment);
checkStep($status?->status === 'captured' && $status->capturedMinor === 1200, 'customer payment status');

$byClass = static function (string $class) use ($journal, $seller, $id): array {
    $rows = array_values(array_filter($journal->listByCausation($seller, $id, 1),
        static fn (array $row): bool => $row['commandClass'] === $class));
    checkStep(count($rows) === 1, "unique {$class}");

    return $rows[0];
};
$allocation = $byClass('allocate')['result']['receipt'];
checkStep($allocation['billingAccountRef'] === $replay['billing_account_ref']
    && $allocation['money']['minor'] === '1200' && $allocation['source']['operationRef'] === 'synthetic-charge', 'allocation');

// The provider is synthetic. Use a recoverable local saga with no outstanding PSP claim.
$saga = [
    'acquisition_id' => $id, 'seller_ref' => $seller, 'authority_epoch' => 1,
    'state' => 'unknown', 'payment_ref' => $payment, 'version' => 1, 'replay_payload' => $replay,
];
$reconcile = static function (bool $compensate) use (&$saga, $ledger, $tasks, $journal, $seller): array {
    $reconciler = new AcquisitionSagaReconciler(
        receivables: $ledger, execution: $tasks, recovery: $journal,
        config: new EdufyBilliumRustConfig(sellerEpochs: [$seller => 1]),
        updateSaga: static function (string $id, string $seller, int $version, array $fields) use (&$saga): array {
            checkStep($saga['version'] === $version && $id === $saga['acquisition_id'] && $seller === $saga['seller_ref'], 'local CAS');

            return $saga = $fields + ['version' => $version + 1] + $saga;
        },
    );

    return $reconciler->reconcileOne($saga, compensate: $compensate);
};
checkStep($reconcile(true)['outcome'] === 'unknown' && $lost, 'lost response');
$result = $reconcile(false);
checkStep($result['outcome'] === 'compensated' && $result['actions'] === ['reverseAllocation:recovered', 'issueCreditNote'], 'recovery');
$reversal = $byClass('reverseAllocation');
checkStep($reversal['result']['receipt']['originalEntryRef'] === $allocation['allocationRef']
    && $journal->findCommandReceipt($seller, Facade::commandKey($id, Facade::STEP_COMPENSATE_REVERSE_ALLOCATION), 1) === $reversal, 'reversal binding');
$byClass('issueCreditNote');
checkStep($reconcile(false)['outcome'] === 'compensated' && $reverseRequests === 1, 'terminal replay');
$events = (new EventFeedClient($transport))->pullDomainEvents($seller, 0, 1)['events'];
foreach (['allocation.applied' => 'allocationRef', 'allocation.reversed' => 'originalEntryRef'] as $name => $field) {
    $matches = array_values(array_filter($events, static fn (array $event): bool => $event['type'] === $name));
    checkStep(count($matches) === 1 && $matches[0]['payload']['receipt'][$field] === $allocation['allocationRef'], $name);
}
$db->table('commerce.bil_acquisitions')->update(['state' => 'compensated', 'min_required_seq' => $result['min_required_seq']]);
checkStep($projection->consume($seller) === count($events), 'projection cursor');
checkStep($projection->consume($seller) === count($events), 'repeat projection');
$cursor = $db->table('commerce.bil_projection_cursors')->sole();
checkStep($cursor->complete_through_journal_seq >= $result['min_required_seq'], 'command coverage');
checkStep($facade->findPaymentByReference($payment)?->status === 'cancelled', 'compensated checkout');
$paymentRow = $db->table('commerce.bil_payment_reconcile_projections')->sole();
checkStep($paymentRow->operation_ref === $payment && $paymentRow->invoice_ref === $replay['invoice_ref']
    && $paymentRow->captured_minor === 1200 && $paymentRow->allocated_minor === 0, 'payment projection');
checkStep($db->table('carrier_outbox')->count() === count($events)
    && $db->table('commerce.bil_document_projections')->count() === 2, 'idempotent publication');

echo "OK: {$flow}, native allocation, lost reversal response, recovery, credit note, event feed, projection, checkout\n";
