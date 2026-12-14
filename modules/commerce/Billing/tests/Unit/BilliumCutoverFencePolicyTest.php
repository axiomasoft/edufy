<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Presentation\Console\BilliumCutoverFenceCommand as Fence;
use Billing\Presentation\Console\BilliumInstallationPassportCommand as Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BilliumCutoverFencePolicyTest extends TestCase
{
    private const PROOF = [
        'epoch' => 7, 'proof_id' => 'proof-7', 'journal_id' => 'callbacks', 'positions' => ['a' => 0, 'b' => 27],
        'all_sellers_fenced' => true, 'background_writes_stopped' => true, 'egress_stopped' => true,
        'installation_frozen' => true, 'all_partitions_saved' => true, 'single_durable_journal' => true,
        'transactions_drained' => true, 'php_read_only' => true, 'rust_quiescent' => true,
        'rust_authority_revoked' => true, 'lifetime_counters_complete' => true,
        'rust_writes' => 0, 'rust_external_effects' => 0, 'unexplained_deltas' => 0,
        'tail_reconciled' => true, 'balances_match_per_scope' => true, 'legacy_receipts_verified' => true,
        'old_sessions_fenced' => true, 'all_sellers_importing' => true,
    ];

    /** @return iterable<array{string, mixed}> */
    public static function unsafeProofs(): iterable
    {
        foreach (['rust_writes', 'rust_external_effects'] as $counter) {
            foreach ([1, -1, null, false, '0', 0.0, []] as $value) {
                yield [$counter, $value];
            }
        }
        foreach (['all_sellers_fenced', 'background_writes_stopped', 'egress_stopped', 'lifetime_counters_complete', 'rust_authority_revoked', 'transactions_drained',
            'single_durable_journal', 'all_partitions_saved', 'rust_quiescent', 'php_read_only', 'installation_frozen'] as $key) {
            yield [$key, false];
        }
        yield ['positions', []];
        yield ['positions', ['a' => 0, 'b' => null]];
        yield ['proof_id', ''];
    }

    #[DataProvider('unsafeProofs')]
    public function test_never_grants_php_on_writes_effects_or_doubt(string $field, mixed $value): void
    {
        $proof = self::PROOF;
        if ($value === null) {
            unset($proof[$field]);
        } else {
            $proof[$field] = $value;
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(Fence::FORBIDDEN);
        Fence::transition('rollback-if-no-writes', static function (string $method) use ($proof): array {
            self::assertSame('revokeAndDrainRust', $method);

            return $proof;
        });
    }

    public function test_exclusive_php_epoch_requires_atomic_recheck_after_revocation(): void
    {
        $calls = [];
        $outcome = Fence::transition('rollback-if-no-writes', static function (string $method, array $params) use (&$calls): array {
            $calls[] = $method;
            if ($method === 'revokeAndDrainRust') {
                return self::PROOF;
            }
            self::assertSame(0, $params['require_rust_writes']);
            self::assertSame(0, $params['require_rust_external_effects']);
            self::assertSame(7, $params['epoch']);
            self::assertSame('proof-7', $params['proof_id']);

            return ['exclusive_writer' => 'php', 'epoch' => 8] + $params + self::PROOF;
        });
        self::assertSame(['revokeAndDrainRust', 'restorePhpIfNoWrites'], $calls);
        self::assertSame('php', $outcome['state']);
        self::assertSame(8, $outcome['epoch']);
    }

    public function test_freeze_journals_and_saves_every_partition_before_activation(): void
    {
        $frozen = Fence::transition('freeze', static function (string $method, array $params): array {
            self::assertSame('freezeInstallation', $method);
            self::assertTrue($params['all_sellers'] && $params['close_commands'] && $params['stop_background_writes']
                && $params['stop_egress'] && $params['drain_transactions'] && $params['persist_partition_positions']
                && $params['journal_callbacks_until_durable']);

            return self::PROOF;
        });
        self::assertSame(self::PROOF['positions'], $frozen['positions']);
        self::assertSame('verified', Fence::transition('verify-zero-delta', fn () => self::PROOF)['state']);
        $calls = [];
        $active = Fence::transition('activate-epoch', static function (string $method, array $params) use (&$calls): array {
            $calls[] = $method;
            if ($method === 'verifyZeroDelta') {
                return self::PROOF;
            }
            self::assertSame(['importing', 'active'], [$params['from_status'], $params['to_status']]);
            self::assertSame(self::PROOF['positions'], $params['positions']);

            return ['exclusive_writer' => 'rust', 'all_sellers_active' => true, 'epoch' => 8] + $params;
        });
        self::assertSame(['verifyZeroDelta', 'bumpEpoch'], $calls);
        self::assertSame('rust', $active['state']);
    }

    public function test_unexplained_delta_never_reaches_bump_epoch(): void
    {
        $this->expectExceptionMessage('Zero delta not proven');
        Fence::transition('activate-epoch', static function (string $method): array {
            self::assertSame('verifyZeroDelta', $method);

            return ['unexplained_deltas' => 1] + self::PROOF;
        });
    }

    public function test_the_final_fenced_recheck_must_also_prove_zero(): void
    {
        $this->expectExceptionMessage(Fence::FORBIDDEN);
        Fence::transition('rollback-if-no-writes', static fn (string $method): array => $method === 'revokeAndDrainRust'
            ? self::PROOF
            : ['epoch' => 8, 'rust_external_effects' => 1, 'exclusive_writer' => 'php', 'journal_owner' => 'php'] + self::PROOF);
    }

    public function test_return_to_the_same_php_epoch_is_forbidden(): void
    {
        $this->expectExceptionMessage(Fence::FORBIDDEN);
        Fence::transition('rollback-if-no-writes', fn () => ['exclusive_writer' => 'php', 'journal_owner' => 'php'] + self::PROOF);
    }

    public function test_missing_evidence_and_a_single_late_callback_block_clean_install(): void
    {
        $unknown = Passport::checks([], [], 0);
        self::assertCount(6, $unknown);
        $evidence = [];
        foreach ($unknown as $check) {
            self::assertFalse($check['empty']);
            $evidence += array_fill_keys(array_keys($check['facts']), 0);
        }
        self::assertNotContains(false, array_column(Passport::checks([], $evidence, 0), 'empty'));
        self::assertFalse(Passport::checks([], ['late_callbacks' => 1] + $evidence, 0)['external_bindings']['empty']);
        foreach (['billium_obligation' => 'obligations', 'billium_inbox_message' => 'in_flight',
            'bil_payment_webhooks' => 'external_bindings', 'billium_document_series' => 'documents',
            'billium_idempotency_receipt' => 'keys_and_receipts', 'trf_grants' => 'rights_and_usage'] as $table => $group) {
            self::assertFalse(Passport::checks([$table => 1], $evidence, 0)[$group]['empty']);
        }
        self::assertFalse(Passport::checks([], $evidence, 1)['keys_and_receipts']['empty']);
    }

    public function test_receipt_store_reference_is_bound_to_its_original_key(): void
    {
        $scope = ['tenant_id' => 'edufy', 'installation_ref' => 'test', 'environment' => 'test'];
        $tokens = iterator_to_array(Passport::tokens(['command_key' => 'key-a', 'seller_ref' => 'seller-a',
            'result' => ['body' => ['receiptRef' => 'opaque+/=']]], $scope, 'billium_idempotency_receipt'), false);
        self::assertCount(1, $tokens);
        self::assertSame($scope + ['seller_ref' => 'seller-a'], $tokens[0]['scope']);
        self::assertSame('key-a', $tokens[0]['command_key']);
        self::assertSame('opaque+/=', $tokens[0]['token']);
    }

    public function test_tokens_preserve_exact_bytes_scope_and_legacy_profile(): void
    {
        $scope = ['tenant_id' => 'edufy', 'installation_ref' => 'test', 'environment' => 'test'];
        $opaque = " /α+==\n";
        $tokens = iterator_to_array(Passport::tokens(['seller_ref' => 'A', 'command_key' => 'original', 'opaque_token' => $opaque,
            'payload' => [['sellerRef' => 'B', 'receiptToken' => $opaque], ['opaqueReceiptToken' => 'third', 'commandKey' => 'other']],
        ], $scope, 'bil_acquisitions'), false);
        self::assertSame([$opaque, $opaque, 'third'], array_column($tokens, 'token'));
        self::assertSame(['A', 'B', 'A'], array_column(array_column($tokens, 'scope'), 'seller_ref'));
        self::assertSame(['original', 'original', 'other'], array_column($tokens, 'command_key'));
        self::assertSame('sha256:'.hash('sha256', $opaque), $tokens[0]['opaque_digest']);
        self::assertSame(['2027-01-legacy-39cf0ef4'], array_unique(array_column($tokens, 'hash_profile')));
    }
}
