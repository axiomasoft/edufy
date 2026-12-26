<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * The installation owner holds the durable fence, journal and monotonic epochs outside
 * the restorable Commerce database. Each admin operation must compare-and-set the
 * supplied fence and epoch under the same installation lock as writer admission.
 */
final class BilliumCutoverFenceCommand extends Command
{
    public const FORBIDDEN = 'ROLLBACK_FORBIDDEN_AFTER_FIRST_RUST_WRITE';

    private const MODES = ['freeze', 'verify-zero-delta', 'activate-epoch', 'rollback-if-no-writes'];

    protected $signature = 'billing:billium-cutover-fence
        {--freeze} {--verify-zero-delta} {--activate-epoch} {--rollback-if-no-writes}
        {--fence= : Unique rehearsal ID shared by all four steps}';

    protected $description = 'Fence an entire isolated Billium installation through its independent admin authority';

    public function handle(EdufyBilliumRustConfig $config): int
    {
        $modes = array_values(array_filter(self::MODES, fn (string $mode): bool => $this->option($mode) === true));
        $id = $this->option('fence');
        if (count($modes) !== 1 || ! is_string($id) || trim($id) === '') {
            $this->error('Specify one mode and a unique --fence ID.');

            return self::INVALID;
        }

        $mode = $modes[0];
        $socket = getenv('BILLIUM_CUTOVER_ADMIN_SOCKET');
        try {
            if (! is_string($socket) || ! str_starts_with($socket, '/')
                || $config->environment !== 'test' || config('edufy-billing-host.environment') !== 'test'
                || config('billium.installation_ref') !== $config->installationRef
                || $config->installationRef === '' || $config->tenant === '') {
                throw new RuntimeException('An isolated test installation and its admin socket are required.');
            }
            $scope = ['tenant_id' => $config->tenant, 'installation_ref' => $config->installationRef,
                'environment' => $config->environment, 'fence_id' => $id];

            $receipt = self::transition($mode, static function (string $method, array $params) use ($socket, $scope): array {
                $request = $scope + ['method' => $method, 'nonce' => bin2hex(random_bytes(24))];

                return self::admin($socket, $request, $params);
            });
            $this->line(json_encode($scope + $receipt, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error($mode === 'rollback-if-no-writes' ? self::FORBIDDEN : 'CUTOVER_NOT_CONFIRMED');
            $this->error('Keep admission closed, retain the callback journal and keep PHP read-only. Recover on Rust.');

            return self::FAILURE;
        }
    }

    /**
     * @param  callable(string, array<string, mixed>): array<string, mixed>  $admin
     * @return array<string, mixed>
     */
    public static function transition(string $mode, callable $admin): array
    {
        $rollback = $mode === 'rollback-if-no-writes';
        $method = match ($mode) {
            'freeze' => 'freezeInstallation',
            'verify-zero-delta', 'activate-epoch' => 'verifyZeroDelta',
            // This operation revokes the target BEFORE reading lifetime counters.
            // Admission stays closed on loss of the reply or any subsequent failure.
            'rollback-if-no-writes' => 'revokeAndDrainRust',
            default => throw new RuntimeException('Unknown cutover mode'),
        };
        $proof = $admin($method, [
            'all_sellers' => true, 'close_commands' => true, 'stop_background_writes' => true,
            'stop_egress' => true, 'journal_callbacks_until_durable' => true, 'drain_transactions' => true,
            'persist_partition_positions' => true, 'require_existing_fence' => $mode !== 'freeze',
        ]);
        $epoch = $proof['epoch'] ?? null;
        $positions = $proof['positions'] ?? null;
        $journal = $proof['journal_id'] ?? null;
        $witness = $proof['proof_id'] ?? null;
        if (! is_int($epoch) || $epoch < 1 || ! is_string($journal) || trim($journal) === ''
            || ! is_string($witness) || trim($witness) === ''
            || ! is_array($positions) || $positions === []
            || ($proof['all_partitions_saved'] ?? null) !== true
            || ($proof['single_durable_journal'] ?? null) !== true
            || ($proof['installation_frozen'] ?? null) !== true
            || ($proof['all_sellers_fenced'] ?? null) !== true
            || ($proof['background_writes_stopped'] ?? null) !== true
            || ($proof['egress_stopped'] ?? null) !== true
            || ($proof['transactions_drained'] ?? null) !== true
            || ($proof['php_read_only'] ?? null) !== true
            || ($proof['rust_quiescent'] ?? null) !== true
            || ($proof['lifetime_counters_complete'] ?? null) !== true
            || ($proof['rust_writes'] ?? null) !== 0 || ($proof['rust_external_effects'] ?? null) !== 0) {
            throw new RuntimeException($rollback ? self::FORBIDDEN : 'Incomplete installation fence');
        }
        foreach ($positions as $position) {
            if (! (is_int($position) && $position >= 0) && ! (is_string($position) && trim($position) !== '')) {
                throw new RuntimeException($rollback ? self::FORBIDDEN : 'Missing partition position');
            }
        }

        $checkpoint = ['epoch' => $epoch, 'journal_id' => $journal, 'positions' => $positions, 'proof_id' => $witness];
        if ($mode === 'freeze') {
            return ['state' => 'frozen'] + $checkpoint;
        }

        if ($rollback) {
            if (($proof['rust_authority_revoked'] ?? null) !== true) {
                throw new RuntimeException(self::FORBIDDEN);
            }
            // Consume a single-use proof. The owner must recheck both counters atomically
            // with granting the new PHP epoch, including when activation never completed.
            $result = $admin('restorePhpIfNoWrites', $checkpoint + [
                'require_rust_writes' => 0, 'require_rust_external_effects' => 0, 'journal_owner' => 'php',
            ]);
            if (($result['rust_writes'] ?? null) !== 0 || ($result['rust_external_effects'] ?? null) !== 0
                || ($result['rust_authority_revoked'] ?? null) !== true) {
                throw new RuntimeException(self::FORBIDDEN);
            }
            $owner = 'php';
        } else {
            if (($proof['unexplained_deltas'] ?? null) !== 0 || ($proof['tail_reconciled'] ?? null) !== true
                || ($proof['balances_match_per_scope'] ?? null) !== true
                || ($proof['legacy_receipts_verified'] ?? null) !== true
                || ($proof['old_sessions_fenced'] ?? null) !== true || ($proof['all_sellers_importing'] ?? null) !== true) {
                throw new RuntimeException('Zero delta not proven');
            }
            if ($mode === 'verify-zero-delta') {
                return ['state' => 'verified'] + $checkpoint;
            }
            // The admin commits the epoch and all seller transitions as a single operation.
            $result = $admin('bumpEpoch', $checkpoint + [
                'all_sellers' => true, 'from_status' => 'importing', 'to_status' => 'active', 'journal_owner' => 'rust',
            ]);
            $owner = 'rust';
        }
        if (! is_int($result['epoch'] ?? null) || $result['epoch'] <= $epoch
            || ($result['exclusive_writer'] ?? null) !== $owner || ($result['journal_owner'] ?? null) !== $owner
            || ($result['journal_id'] ?? null) !== $journal || ($result['proof_id'] ?? null) !== $witness
            || (! $rollback && ($result['all_sellers_active'] ?? null) !== true)) {
            throw new RuntimeException($rollback ? self::FORBIDDEN : 'Unconfirmed epoch');
        }

        return ['state' => $owner, 'epoch' => $result['epoch']] + $checkpoint;
    }

    /**
     * Owner-only Unix socket, one newline-delimited request/reply per call. Never accept
     * counters via CLI, cached files or the seller data plane.
     *
     * @param  array<string, string>  $request
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function admin(string $socket, array $request, array $params): array
    {
        $stream = stream_socket_client('unix://'.$socket, timeout: 3);
        if ($stream === false) {
            throw new RuntimeException('Admin unavailable');
        }
        try {
            stream_set_timeout($stream, 20);
            $line = json_encode($request + ['params' => $params], JSON_THROW_ON_ERROR)."\n";
            if (fwrite($stream, $line) !== strlen($line) || ! is_string($reply = fgets($stream, 1048576))
                || ! str_ends_with($reply, "\n")) {
                throw new RuntimeException('Incomplete admin exchange');
            }
            $response = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($response) || ($response['ok'] ?? null) !== true || ! is_array($response['result'] ?? null)) {
                throw new RuntimeException('Admin operation denied');
            }
            foreach ($request as $key => $value) {
                if (($response[$key] ?? null) !== $value) {
                    throw new RuntimeException('Unbound proof');
                }
            }

            $receipt = [];
            foreach ($response['result'] as $name => $value) {
                if (! is_string($name)) {
                    throw new RuntimeException('Invalid receipt field');
                }
                $receipt[$name] = $value;
            }

            return $receipt;
        } finally {
            fclose($stream);
        }
    }
}
