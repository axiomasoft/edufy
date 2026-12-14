<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Accredify\JsonCanonicalize\JCS;
use Billing\Contracts\Payments\CheckoutPaymentRequest;
use Billing\Infrastructure\BilliumRust\AcquisitionSagaReconciler;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use DateTimeImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BilliumRustFacadeSagaTest extends TestCase
{
    public function test_default_billing_engine_remains_php(): void
    {
        $defaults = EdufyBilliumRustConfig::defaults();
        self::assertSame(EdufyBilliumRustConfig::ENGINE_PHP, $defaults['engine']);
        self::assertFalse($defaults['outgoing_enabled']);

        $cfg = EdufyBilliumRustConfig::fromConfig([]);
        self::assertSame(EdufyBilliumRustConfig::ENGINE_PHP, $cfg->engine);
        self::assertSame(EdufyBilliumRustConfig::ENGINE_RUST_SHADOW, EdufyBilliumRustConfig::fromConfig(['engine' => 'rust_shadow'])->engine);
        self::assertSame(EdufyBilliumRustConfig::ENGINE_RUST, EdufyBilliumRustConfig::fromConfig(['engine' => 'rust'])->engine);

        $this->expectException(InvalidArgumentException::class);
        EdufyBilliumRustConfig::fromConfig(['engine' => 'invalid_engine']);
    }

    public function test_steps_0_to_3_commit_saga_before_rust_and_track_min_required_seq(): void
    {
        $events = [];
        $sagas = [];
        $outbox = [];
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x31", 32));
        $http = new Factory;

        $http->fake(function ($request) use ($serverPair, &$events) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? '';
            $events[] = 'rust:'.$op;

            return match ($op) {
                'issueInvoiceForObligation' => $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '11',
                    'receipt' => ['invoice_ref' => 'inv-101', 'journal_seq' => 11],
                ]),
                'declareSettlementIntent' => $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '12',
                    'receipt' => ['intent_ref' => 'intent:pay-1', 'journal_seq' => 12],
                ]),
                'dispatchPayment' => $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '15',
                    'receipt' => ['task_id' => 'tsk_01', 'execution_id' => $body['command']['input']['execution_id'], 'journal_seq' => 15],
                ]),
                default => self::fail("Unexpected Rust operation {$op}"),
            };
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            defaultSellerRef: 'seller:school:A',
            sellerEpochs: ['seller:school:A' => 4],
        );

        $facade = new BilliumRustPaymentFacade(
            new ReceivablesClient($transport),
            new ExecutionTaskClient($transport),
            $config,
            sellerResolver: static fn (): array => ['seller_ref' => 'seller:school:A', 'authority_epoch' => 4, 'billing_account_ref' => 'acc:1'],
            commitStep0: static function (array $row, array $event) use (&$events, &$sagas, &$outbox): array {
                $events[] = 'step0:commit_saga_and_outbox';
                $sagas[$row['acquisition_id']] = $row;
                $outbox[] = $event;

                return $row;
            },
            updateSaga: static function (string $id, array $fields) use (&$events, &$sagas): void {
                $events[] = 'db:update:'.$fields['state'];
                $sagas[$id] = array_merge($sagas[$id], $fields);
            },
            findSaga: static fn (string $ref): ?array => null,
        );

        $status = $facade->initiateAcquiringPayment($this->sampleRequest('pay-1', 'ord-1'));

        self::assertSame('pending', $status->status);
        self::assertSame('pay-1', $status->billiumOperationRef);
        self::assertSame([
            'step0:commit_saga_and_outbox',
            'rust:issueInvoiceForObligation',
            'db:update:invoiced',
            'rust:declareSettlementIntent',
            'db:update:intent_declared',
            'rust:dispatchPayment',
            'db:update:admitted',
        ], $events);
        self::assertCount(1, $outbox);

        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-1');
        self::assertSame('admitted', $sagas[$acqId]['state']);
        self::assertSame(15, $sagas[$acqId]['min_required_seq']);
        self::assertSame('inv-101', $sagas[$acqId]['invoice_ref']);
        self::assertSame(BilliumRustPaymentFacade::executionIdFor($acqId, 'pay-1'), $sagas[$acqId]['execution_id']);
    }

    public function test_timeout_marks_unknown_never_failed_and_reconciler_recovers_via_find_command_receipt(): void
    {
        $sagas = [];
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x32", 32));
        $http = new Factory;
        $capturedCommandKeys = [];

        $http->fake(function ($request) use ($serverPair, &$capturedCommandKeys) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'] ?? null;
            $query = $body['query'] ?? null;

            if ($op === 'issueInvoiceForObligation') {
                $capturedCommandKeys['invoice'][] = $envelope['command_key'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '21',
                    'receipt' => ['invoice_ref' => 'inv-timeout-1', 'journal_seq' => 21],
                ]);
            }
            if ($op === 'declareSettlementIntent') {
                $capturedCommandKeys['intent'][] = $envelope['command_key'];
                if (count($capturedCommandKeys['intent']) === 1) {
                    throw new ConnectionException('Simulated Rust timeout on Step 2');
                }

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '22',
                    'receipt' => ['intent_ref' => 'intent:pay-timeout', 'journal_seq' => 22],
                ]);
            }
            if ($op === 'dispatchPayment') {
                $capturedCommandKeys['admit'][] = $envelope['command_key'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '25',
                    'receipt' => ['execution_id' => $body['command']['input']['execution_id'], 'journal_seq' => 25],
                ]);
            }
            if ($query === 'findCommandReceipt') {
                $key = $body['commandKey'];
                $isInvoiceKey = in_array($key, $capturedCommandKeys['invoice'] ?? [], true);

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipt' => $isInvoiceKey ? ['invoice_ref' => 'inv-timeout-1', 'journal_seq' => 21] : null,
                ]);
            }
            if ($query === 'listByCausation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipts' => [['invoice_ref' => 'inv-timeout-1', 'journal_seq' => 21]],
                ]);
            }

            self::fail('Unexpected request: '.$request->body());
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            defaultSellerRef: 'seller:school:A',
            sellerEpochs: ['seller:school:A' => 5],
        );

        $updateSaga = static function (string $id, array $fields) use (&$sagas): void {
            $sagas[$id] = array_merge($sagas[$id], $fields);
        };

        $facade = new BilliumRustPaymentFacade(
            new ReceivablesClient($transport),
            new ExecutionTaskClient($transport),
            $config,
            sellerResolver: static fn (): array => ['seller_ref' => 'seller:school:A', 'authority_epoch' => 5],
            commitStep0: static function (array $row) use (&$sagas): array {
                $sagas[$row['acquisition_id']] = $row;

                return $row;
            },
            updateSaga: $updateSaga,
            findSaga: static fn (): ?array => null,
        );

        $status = $facade->initiateAcquiringPayment($this->sampleRequest('pay-timeout', 'ord-timeout'));
        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-timeout');

        // Timeout MUST mark saga 'unknown', NEVER 'failed'.
        self::assertSame('pending', $status->status);
        self::assertSame('unknown', $sagas[$acqId]['state']);
        self::assertNotSame('failed', $sagas[$acqId]['state']);
        self::assertSame(21, $sagas[$acqId]['min_required_seq']);

        $reconciler = new AcquisitionSagaReconciler(
            new ReceivablesClient($transport),
            new ExecutionTaskClient($transport),
            new ReceiptRecoveryClient($transport),
            $config,
            loadStuck: static fn (): array => array_values($sagas),
            updateSaga: $updateSaga,
        );

        $summary = $reconciler->reconcilePending('seller:school:A');
        self::assertSame(1, $summary['advanced']);
        self::assertSame(0, $summary['still_unknown']);
        self::assertSame('admitted', $sagas[$acqId]['state']);
        self::assertSame(25, $sagas[$acqId]['min_required_seq']);

        // Step 1 was already found via findCommandReceipt and NOT re-issued; Step 2 reused the exact command_key.
        self::assertCount(1, $capturedCommandKeys['invoice']);
        self::assertCount(2, $capturedCommandKeys['intent']);
        self::assertSame($capturedCommandKeys['intent'][0], $capturedCommandKeys['intent'][1]);
        self::assertCount(1, $capturedCommandKeys['admit']);
    }

    public function test_switching_two_schools_in_one_process_has_zero_context_leakage(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x33", 32));
        $http = new Factory;
        $seenEnvelopes = [];
        $seq = 100;

        $http->fake(function ($request) use ($serverPair, &$seenEnvelopes, &$seq) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $seenEnvelopes[] = [
                'seller_ref' => $envelope['seller_ref'],
                'authority_epoch' => $envelope['authority_epoch'],
                'path' => $envelope['path'],
                'causation_ref' => $envelope['causation_ref'],
                'operation' => $body['command']['operation'],
            ];
            $seq++;

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => (string) $seq,
                'receipt' => [
                    'invoice_ref' => 'inv-'.$envelope['seller_ref'],
                    'execution_id' => $body['command']['input']['execution_id'] ?? null,
                    'journal_seq' => $seq,
                ],
            ]);
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(
            engine: EdufyBilliumRustConfig::ENGINE_RUST,
            sellerEpochs: ['seller:school:A' => 7, 'seller:school:B' => 9],
        );

        $activeSchool = 'seller:school:A';
        $sagas = [];
        $facade = new BilliumRustPaymentFacade(
            new ReceivablesClient($transport),
            new ExecutionTaskClient($transport),
            $config,
            sellerResolver: static function () use (&$activeSchool, $config): array {
                return [
                    'seller_ref' => $activeSchool,
                    'authority_epoch' => $config->authorityEpochFor($activeSchool),
                ];
            },
            commitStep0: static function (array $row) use (&$sagas): array {
                $sagas[$row['acquisition_id']] = $row;

                return $row;
            },
            updateSaga: static function (string $id, array $fields) use (&$sagas): void {
                $sagas[$id] = array_merge($sagas[$id], $fields);
            },
            findSaga: static fn (): ?array => null,
        );

        $facade->initiateAcquiringPayment($this->sampleRequest('pay-school-a', 'ord-a'));

        $activeSchool = 'seller:school:B';
        $facade->initiateAcquiringPayment($this->sampleRequest('pay-school-b', 'ord-b'));

        self::assertCount(6, $seenEnvelopes);
        foreach (array_slice($seenEnvelopes, 0, 3) as $entry) {
            self::assertSame('seller:school:A', $entry['seller_ref']);
            self::assertSame(7, $entry['authority_epoch']);
            self::assertStringContainsString('/sellers/seller%3Aschool%3AA/', $entry['path']);
        }
        foreach (array_slice($seenEnvelopes, 3, 3) as $entry) {
            self::assertSame('seller:school:B', $entry['seller_ref']);
            self::assertSame(9, $entry['authority_epoch']);
            self::assertStringContainsString('/sellers/seller%3Aschool%3AB/', $entry['path']);
        }

        $acqA = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-school-a');
        $acqB = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:B', 'pay-school-b');
        self::assertSame('seller:school:A', $sagas[$acqA]['seller_ref']);
        self::assertSame('seller:school:B', $sagas[$acqB]['seller_ref']);
        self::assertNotSame($acqA, $acqB);
    }

    public function test_reconciler_compensates_issued_invoice_via_credit_note(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x34", 32));
        $http = new Factory;
        $calledOps = [];

        $http->fake(function ($request) use ($serverPair, &$calledOps) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipt' => ['invoice_ref' => 'inv-comp-1', 'journal_seq' => 30],
                ]);
            }
            if (($body['query'] ?? null) === 'listByCausation') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'receipts' => [['invoice_ref' => 'inv-comp-1', 'journal_seq' => 30]],
                ]);
            }
            $calledOps[] = $body['command']['operation'];

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '31',
                'receipt' => ['credit_note_ref' => 'cn-1', 'journal_seq' => 31],
            ]);
        })->preventStrayRequests();

        $transport = $this->makeTransport($http, $serverPair);
        $config = new EdufyBilliumRustConfig(sellerEpochs: ['seller:school:A' => 2]);
        $updated = [];

        $reconciler = new AcquisitionSagaReconciler(
            new ReceivablesClient($transport),
            new ExecutionTaskClient($transport),
            new ReceiptRecoveryClient($transport),
            $config,
            updateSaga: static function (string $id, array $fields) use (&$updated): void {
                $updated[$id] = $fields;
            },
        );

        $acqId = BilliumRustPaymentFacade::acquisitionIdFor('seller:school:A', 'pay-comp');
        $result = $reconciler->reconcileOne([
            'acquisition_id' => $acqId,
            'seller_ref' => 'seller:school:A',
            'authority_epoch' => 2,
            'order_ref' => 'ord-comp',
            'payment_ref' => 'pay-comp',
            'state' => 'unknown',
            'min_required_seq' => 30,
        ], compensate: true);

        self::assertSame('compensated', $result['outcome']);
        self::assertSame(['issueCreditNote'], $calledOps);
        self::assertSame('compensated', $updated[$acqId]['state']);
        self::assertSame(31, $updated[$acqId]['min_required_seq']);
    }

    private function sampleRequest(string $paymentRef, string $orderRef): CheckoutPaymentRequest
    {
        return new CheckoutPaymentRequest(
            paymentReference: $paymentRef,
            orderRef: $orderRef,
            orderNumber: 'ORD-001',
            amountMinor: 150000,
            currency: 'RUB',
            customerRef: 'school:11111111-1111-4111-8111-111111111111',
            placedAt: new DateTimeImmutable('2026-12-14T10:00:00Z'),
            customerEmail: 'billing@school.test',
            taxMinor: 25000,
            lines: [
                [
                    'id' => 'line-1',
                    'component' => 'subscription.base',
                    'name' => 'School Portal Plan',
                    'quantity' => 1,
                    'total' => 150000,
                    'tax' => 25000,
                ],
            ],
        );
    }

    private function makeTransport(Factory $http, string $serverPair): SignedTransport
    {
        return new SignedTransport(
            $http,
            'http://127.0.0.1:8080',
            'host',
            str_repeat('0b', 32),
            'server',
            bin2hex(sodium_crypto_sign_publickey($serverPair)),
            [
                'tenant' => 'edufy',
                'installation_ref' => 'edufy-test',
                'environment' => 'test',
            ],
        );
    }

    /** @param array<string, mixed> $payload */
    private function signedJson(string $serverPair, array $payload, int $status = 200, string $contentType = 'application/json'): \GuzzleHttp\Promise\PromiseInterface
    {
        $canonical = (new JCS)->canonicalizeValue($payload);
        $sig = sodium_crypto_sign_detached($canonical, sodium_crypto_sign_secretkey($serverPair));

        return Factory::response($canonical, $status, [
            'Content-Type' => $contentType,
            SignatureKeys::HEADER => 'ed25519;kid=server;sig='.sodium_bin2base64($sig, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
        ]);
    }
}
