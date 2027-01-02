<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Infrastructure\BilliumRust\AcquisitionSagaReconciler;
use Billing\Infrastructure\BilliumRust\BilliumRustPaymentFacade as Facade;
use Billing\Tests\Support\SignedBilliumHttpFake;
use Billium\Laravel\ExecutionTaskClient;
use Billium\Laravel\ReceiptRecoveryClient;
use Billium\Laravel\ReceivablesClient;
use Billium\Laravel\Wire\SignedTransport;
use Illuminate\Http\Client\ConnectionException;
use PHPUnit\Framework\TestCase;

final class AllocationCompensationTest extends TestCase
{
    private const string SELLER = 'seller:school:A';

    private array $saga;

    private array $history;

    private array $writes = [];

    protected function setUp(): void
    {
        $id = Facade::acquisitionIdFor(self::SELLER, 'pay');
        $this->saga = [
            'acquisition_id' => $id, 'seller_ref' => self::SELLER, 'authority_epoch' => 1,
            'payment_ref' => 'pay', 'version' => 1, 'state' => 'unknown', 'min_required_seq' => 8,
            'replay_payload' => [
                'acquisition_id' => $id, 'seller_ref' => self::SELLER,
                'billing_account_ref' => 'account', 'invoice_ref' => 'inv', 'obligation_ref' => 'debt',
                'payment_ref' => 'pay', 'intent_ref' => 'intent', 'provider' => 'bank',
                'currency' => 'RUB', 'amount_minor' => 1200,
            ],
        ];
        $this->history = [$this->row('allocate', 'allocate:pay', '40', [
            'allocationRef' => 'entry', 'billingAccountRef' => 'account', 'operationRef' => 'pay',
            'obligationRef' => 'debt', 'businessIntentRef' => 'intent', 'invoiceRef' => 'inv',
            'cause' => 'settlement_intent', 'money' => ['currency' => 'RUB', 'minor' => '1200'],
            'source' => ['kind' => 'payment', 'sourceAuthority' => 'bank', 'operationRef' => 'provider-id'],
        ])];
    }

    private function row(string $op, string $key, string $seq, array $receipt): array
    {
        return [
            'commandKey' => $key, 'commandClass' => $op, 'causationRef' => $this->saga['acquisition_id'],
            'hashProfile' => '2027-01', 'opaqueDigest' => 'sha256:'.str_repeat('a', 64),
            'seller_ref' => self::SELLER, 'journal_seq' => $seq,
            'result' => ['seller_ref' => self::SELLER, 'journal_seq' => $seq, 'receipt' => ['operation' => $op] + $receipt],
        ];
    }

    private function reconcile(bool $compensate = true, string $fault = ''): array
    {
        $fake = new SignedBilliumHttpFake(defaultSellerRef: self::SELLER, handler: function ($request) use ($fault) {
            $body = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
            $reply = ['seller_ref' => self::SELLER];
            if (($body['query'] ?? null) === 'findCommandReceipt') {
                $journal = array_column($this->history, null, 'commandKey');

                return $reply + ['receipt' => $journal[$body['commandKey']] ?? null];
            }
            if (($body['query'] ?? null) === 'listByCausation') {
                self::assertSame($this->saga['acquisition_id'], $body['causationRef']);

                return $reply + ['receipts' => $this->history];
            }
            $op = $body['command']['operation'];
            $this->writes[] = $op;
            $input = $body['command']['input'];
            if ($op === 'reverseAllocation') {
                $id = $this->saga['acquisition_id'];
                self::assertSame(Facade::commandKey($id, Facade::STEP_COMPENSATE_REVERSE_ALLOCATION), $body['commandKey']);
                self::assertSame([
                    'billingAccountRef' => 'account', 'cause' => 'acquisition_saga_compensation',
                    'originalEntryRef' => 'entry', 'remainder' => null, 'reversalRef' => 'rev:'.$id,
                ], $input);
            } else {
                self::assertSame('issueCreditNote', $op);
                self::assertSame('open_only', $input['mode']);
            }
            $record = $this->row($op, $body['commandKey'], $op === 'reverseAllocation' ? '41' : '42', $input);
            $this->history[] = $record;
            if ($fault === 'lost-'.$op) {
                throw new ConnectionException('Lost response');
            }
            if ($fault === 'wrong-'.$op) {
                $record['result']['receipt']['billingAccountRef'] = 'another';
            }

            return $record['result'];
        });
        $cfg = $fake->config();
        $transport = new SignedTransport($fake->http, $cfg->origin, $cfg->clientKid, $cfg->clientSeed,
            $cfg->serverKid, $cfg->serverPublicKey, $cfg->transportOptions());
        $reconciler = new AcquisitionSagaReconciler(
            new ReceivablesClient($transport), new ExecutionTaskClient($transport), new ReceiptRecoveryClient($transport), $cfg,
            updateSaga: function (string $id, string $seller, int $version, array $fields): array {
                self::assertSame($this->saga['version'], $version);

                return $this->saga = $fields + ['version' => $version + 1] + $this->saga;
            },
        );

        return $reconciler->reconcileOne($this->saga, compensate: $compensate);
    }

    public function test_lost_replies_recover_exact_receipts_without_repeating_either_command(): void
    {
        self::assertSame('unknown', $this->reconcile(fault: 'lost-reverseAllocation')['outcome']);
        self::assertSame('entry', $this->saga['replay_payload']['compensation_intent']['allocation_ref']);
        self::assertSame('unknown', $this->reconcile(false, 'lost-issueCreditNote')['outcome']);
        $recovered = $this->reconcile(false);
        self::assertSame('compensated', $recovered['outcome']);
        self::assertSame(42, $recovered['min_required_seq']);
        self::assertSame(['reverseAllocation:recovered', 'issueCreditNote:recovered'], $recovered['actions']);
        self::assertSame(['reverseAllocation', 'issueCreditNote'], $this->writes);
    }

    public function test_foreign_partial_or_ambiguous_allocation_cannot_trigger_a_write(): void
    {
        $this->saga['replay_payload']['verified_dispatch'] = [
            'provider_status' => 'failed', 'external_payment_ref' => 'provider-id',
        ];
        $valid = $this->history[0];
        foreach ([
            ['causationRef' => 'another'], ['seller_ref' => 'elsewhere'], ['hashProfile' => 'other'],
            ['journal_seq' => '0'], ['commandClass' => 'another'], ['result' => ['seller_ref' => 'elsewhere']],
            ['result' => ['receipt' => ['billingAccountRef' => 'foreign']]],
            ['result' => ['receipt' => ['money' => ['minor' => '1199']]]],
            ['result' => ['receipt' => ['source' => ['sourceAuthority' => 'other-bank']]]],
            ['result' => ['receipt' => ['source' => ['operationRef' => 'another-provider-id']]]],
            ['result' => ['receipt' => ['allocationRef' => '']]],
        ] as $invalid) {
            $this->history = [array_replace_recursive($valid, $invalid)];
            self::assertSame('unknown', $this->reconcile()['outcome']);
        }
        $this->history = [$valid, $valid];
        self::assertSame('unknown', $this->reconcile()['outcome']);
        self::assertSame([], $this->writes);
        self::assertSame(8, $this->saga['min_required_seq']);
    }

    public function test_unrelated_or_missing_reversal_cannot_complete_compensation(): void
    {
        self::assertSame('unknown', $this->reconcile(fault: 'wrong-reverseAllocation')['outcome']);
        $valid = $this->history;
        foreach ([
            ['commandKey' => 'another'], ['causationRef' => 'other'],
            ['result' => ['receipt' => ['reversalRef' => 'wrong']]],
            ['result' => ['receipt' => ['originalEntryRef' => 'other']]],
            ['result' => ['receipt' => ['remainder' => ['minor' => '1', 'currency' => 'RUB']]]],
        ] as $invalid) {
            $this->history[1] = array_replace_recursive($valid[1], $invalid);
            self::assertSame('unknown', $this->reconcile(false)['outcome']);
        }
        $this->history = [$valid[1]];
        self::assertSame('unknown', $this->reconcile(false)['outcome']);
        $this->history = [];
        self::assertSame('unknown', $this->reconcile(false)['outcome']);
        self::assertSame(['reverseAllocation'], $this->writes);
    }

    public function test_bad_credit_confirmation_cannot_finalize_an_otherwise_valid_reversal(): void
    {
        self::assertSame('unknown', $this->reconcile(fault: 'wrong-issueCreditNote')['outcome']);
        self::assertSame('compensated', $this->reconcile(false)['outcome']);
        self::assertSame(['reverseAllocation', 'issueCreditNote'], $this->writes);
    }
}
