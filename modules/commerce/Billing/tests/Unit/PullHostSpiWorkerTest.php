<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Accredify\JsonCanonicalize\JCS;
use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billing\Infrastructure\BilliumRust\PullHostSpiWorker;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\Wire\SignatureKeys;
use Billium\Laravel\Wire\SignedTransport;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\TestCase;

final class PullHostSpiWorkerTest extends TestCase
{
    public function test_leases_dispatch_payment_sends_idempotence_key_equal_to_execution_id_and_completes_task(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x41", 32));
        $http = new Factory;
        $rustRequests = [];

        $http->fake(function ($request) use ($serverPair, &$rustRequests) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];
            $rustRequests[] = ['operation' => $op, 'input' => $body['command']['input']];

            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '41',
                    'tasks' => [
                        [
                            'task_id' => 'tsk_dispatch_01',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'lease_tok_1',
                            'authority_epoch' => 3,
                            'causation_ref' => 'acq-01',
                            'payload' => [
                                'provider' => 'yookassa',
                                'execution_id' => 'exec:acq-01:pay-01',
                                'amount_minor' => 150000,
                                'currency' => 'RUB',
                            ],
                        ],
                    ],
                ]);
            }

            if ($op === 'completeHostTask') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '42',
                    'task_id' => $body['command']['input']['task_id'],
                    'state' => 'completed',
                ]);
            }

            self::fail("Unexpected operation {$op}");
        })->preventStrayRequests();

        $config = new EdufyBilliumRustConfig(
            outgoingEnabled: true,
            sellerEpochs: ['seller:school:A' => 3],
        );

        $dispatched = [];
        $worker = new PullHostSpiWorker(
            new ExecutionTaskClient($this->makeTransport($http, $serverPair)),
            $config,
            paymentDispatcher: static function (array $task, string $executionId, array $headers) use (&$dispatched): array {
                $dispatched[] = ['task_id' => $task['task_id'], 'execution_id' => $executionId, 'headers' => $headers];

                return [
                    'provider' => 'yookassa',
                    'execution_id' => $executionId,
                    'external_payment_ref' => 'yk_999',
                    'provider_status' => 'pending',
                ];
            },
        );

        $stats = $worker->pollOnce('seller:school:A');

        self::assertSame(1, $stats['leased']);
        self::assertSame(1, $stats['completed']);
        self::assertSame(0, $stats['blocked_outgoing']);
        self::assertSame(0, $stats['parked_stale_epoch']);

        self::assertCount(1, $dispatched);
        self::assertSame('exec:acq-01:pay-01', $dispatched[0]['execution_id']);
        self::assertSame('exec:acq-01:pay-01', $dispatched[0]['headers']['Idempotence-Key']);

        self::assertSame(['dispatch_payment', 'render_document', 'fiscalize'], $rustRequests[0]['input']['kinds']);
        self::assertSame(16, $rustRequests[0]['input']['max']);
        self::assertSame(30, $rustRequests[0]['input']['lease_ttl_sec']);
        self::assertSame('completeHostTask', $rustRequests[1]['operation']);
        self::assertSame('tsk_dispatch_01', $rustRequests[1]['input']['task_id']);
        self::assertSame('lease_tok_1', $rustRequests[1]['input']['lease_token']);
        self::assertSame('yk_999', $rustRequests[1]['input']['result']['external_payment_ref']);
    }

    public function test_blocks_real_payment_dispatch_when_outgoing_enabled_is_false(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x42", 32));
        $http = new Factory;
        $completeCalls = 0;

        $http->fake(function ($request) use ($serverPair, &$completeCalls) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            if ($body['command']['operation'] === 'completeHostTask') {
                $completeCalls++;
            }

            return $this->signedJson($serverPair, [
                'seller_ref' => $envelope['seller_ref'],
                'journal_seq' => '51',
                'tasks' => [
                    [
                        'task_id' => 'tsk_blocked_01',
                        'kind' => 'dispatch_payment',
                        'lease_token' => 'lease_tok_2',
                        'authority_epoch' => 3,
                        'payload' => [
                            'provider' => 'yookassa',
                            'execution_id' => 'exec:blocked:01',
                        ],
                    ],
                ],
            ]);
        })->preventStrayRequests();

        $config = new EdufyBilliumRustConfig(
            outgoingEnabled: false,
            sellerEpochs: ['seller:school:A' => 3],
        );

        $egressCalls = 0;
        $worker = new PullHostSpiWorker(
            new ExecutionTaskClient($this->makeTransport($http, $serverPair)),
            $config,
            paymentDispatcher: static function () use (&$egressCalls): array {
                $egressCalls++;

                return ['unexpected' => true];
            },
        );

        $stats = $worker->pollOnce('seller:school:A');

        self::assertSame(1, $stats['leased']);
        self::assertSame(0, $stats['completed']);
        self::assertSame(1, $stats['blocked_outgoing']);
        self::assertSame('blocked_outgoing_disabled', $stats['tasks'][0]['status']);
        self::assertSame(0, $egressCalls);
        self::assertSame(0, $completeCalls);
    }

    public function test_handles_parked_stale_epoch_on_leased_task_and_on_completion_conflict(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x43", 32));
        $http = new Factory;
        $dispatched = [];

        $http->fake(function ($request) use ($serverPair) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];

            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '60',
                    'tasks' => [
                        [
                            'task_id' => 'tsk_stale_pre',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok_stale_1',
                            'state' => 'parked_stale_epoch',
                            'authority_epoch' => 4,
                            'payload' => ['execution_id' => 'exec:stale:1'],
                        ],
                        [
                            'task_id' => 'tsk_stale_epoch_num',
                            'kind' => 'dispatch_payment',
                            'lease_token' => 'tok_stale_2',
                            'authority_epoch' => 2,
                            'payload' => ['execution_id' => 'exec:stale:2'],
                        ],
                        [
                            'task_id' => 'tsk_stale_on_complete',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_stale_3',
                            'authority_epoch' => 5,
                            'payload' => ['legal_document_ref' => 'doc:3'],
                        ],
                    ],
                ]);
            }

            if ($op === 'completeHostTask') {
                return $this->signedJson(
                    $serverPair,
                    [
                        'code' => 'stale_authority_epoch',
                        'title' => 'Stale authority epoch',
                        'detail' => 'Task parked due to authority epoch bump',
                        'status' => 409,
                    ],
                    status: 409,
                    contentType: 'application/problem+json',
                );
            }

            self::fail("Unexpected operation {$op}");
        })->preventStrayRequests();

        $config = new EdufyBilliumRustConfig(
            outgoingEnabled: true,
            sellerEpochs: ['seller:school:A' => 5],
        );

        $worker = new PullHostSpiWorker(
            new ExecutionTaskClient($this->makeTransport($http, $serverPair)),
            $config,
            paymentDispatcher: static function (array $task) use (&$dispatched): array {
                $dispatched[] = $task['task_id'];

                return ['ok' => true];
            },
            documentRenderer: static fn (array $task): array => [
                'vaulter_file_ref' => 'vaulter:doc-3',
                'pdf_sha256' => 'sha256:'.str_repeat('a', 64),
            ],
        );

        $stats = $worker->pollOnce('seller:school:A');

        self::assertSame(3, $stats['leased']);
        self::assertSame(0, $stats['completed']);
        self::assertSame(3, $stats['parked_stale_epoch']);
        self::assertSame([], $dispatched);
        self::assertSame('parked_stale_epoch', $stats['tasks'][0]['status']);
        self::assertSame('parked_stale_epoch', $stats['tasks'][1]['status']);
        self::assertSame('parked_stale_epoch', $stats['tasks'][2]['status']);
    }

    public function test_leases_and_completes_render_document_and_fiscalize_tasks(): void
    {
        $serverPair = sodium_crypto_sign_seed_keypair(str_repeat("\x44", 32));
        $http = new Factory;
        $completed = [];

        $http->fake(function ($request) use ($serverPair, &$completed) {
            $envelope = json_decode($request->header('X-Billium-Envelope')[0], true, flags: JSON_THROW_ON_ERROR);
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $op = $body['command']['operation'];

            if ($op === 'leaseHostTasks') {
                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '70',
                    'tasks' => [
                        [
                            'task_id' => 'tsk_render_01',
                            'kind' => 'render_document',
                            'lease_token' => 'tok_r1',
                            'authority_epoch' => 4,
                            'payload' => ['legal_document_ref' => 'legal:inv-1'],
                        ],
                        [
                            'task_id' => 'tsk_fiscal_01',
                            'kind' => 'fiscalize',
                            'lease_token' => 'tok_f1',
                            'authority_epoch' => 4,
                            'payload' => ['external_id' => 'atol:ext-1'],
                        ],
                    ],
                ]);
            }

            if ($op === 'completeHostTask') {
                $completed[$body['command']['input']['task_id']] = $body['command']['input']['result'];

                return $this->signedJson($serverPair, [
                    'seller_ref' => $envelope['seller_ref'],
                    'journal_seq' => '71',
                    'task_id' => $body['command']['input']['task_id'],
                    'state' => 'completed',
                ]);
            }

            self::fail("Unexpected operation {$op}");
        })->preventStrayRequests();

        $config = new EdufyBilliumRustConfig(
            outgoingEnabled: false,
            sellerEpochs: ['seller:school:B' => 4],
        );

        $worker = new PullHostSpiWorker(
            new ExecutionTaskClient($this->makeTransport($http, $serverPair)),
            $config,
            documentRenderer: static fn (array $task): array => [
                'vaulter_file_ref' => 'files.documents:vault-1',
                'pdf_sha256' => 'sha256:'.str_repeat('b', 64),
            ],
            fiscalizer: static fn (array $task): array => [
                'driver_id' => 'atol',
                'receipt_uuid' => 'atol-uuid-1',
            ],
        );

        $stats = $worker->pollOnce('seller:school:B');

        self::assertSame(2, $stats['leased']);
        self::assertSame(2, $stats['completed']);
        self::assertSame('files.documents:vault-1', $completed['tsk_render_01']['vaulter_file_ref']);
        self::assertSame('atol-uuid-1', $completed['tsk_fiscal_01']['receipt_uuid']);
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
