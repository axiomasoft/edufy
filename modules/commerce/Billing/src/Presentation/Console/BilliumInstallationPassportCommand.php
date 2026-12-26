<?php

declare(strict_types=1);

namespace Billing\Presentation\Console;

use Billing\Infrastructure\BilliumRust\EdufyBilliumRustConfig;
use Billium\Core\Database\BilliumSchemaSetProvider;
use Billium\Core\Database\ExecutionSchemaSetProvider;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class BilliumInstallationPassportCommand extends Command
{
    private const UNRESOLVED = 'DIRECT_IMPORT_UNREPRODUCIBLE_TOKEN';

    private const LEGACY = '2027-01-legacy-39cf0ef4';

    private const PROFILES = [
        self::LEGACY => ['mode' => 'verify_only', 'schema_hash' => 'sha256:1795bcd7665d30de73b9591f42dd016f163f29e57a017072ad3829e4516fb8de'],
        '2027-01' => ['mode' => 'active', 'schema_hash' => 'sha256:df22020ea1cd1761b84d9260ba733483ecce9bc6c6fa293f36b7fdf6b32e4147'],
    ];

    // Keep owner observations independent. In particular, zero local webhook rows
    // cannot attest that a provider has no delayed confirmations left.
    private const CHECKS = [
        'obligations' => ['open_balances', 'refund_capacity', 'debts'],
        'in_flight' => ['queues', 'unknown_outcomes', 'subscriber_positions', 'scheduled_jobs'],
        'external_bindings' => ['provider_bindings', 'late_callbacks', 'pending_refunds'],
        'documents' => ['issued_numbers', 'shared_series', 'vaulter', 'files'],
        'keys_and_receipts' => ['legacy_keys', 'legacy_receipts'],
        'rights_and_usage' => ['tariffler', 'controllm', 'deferred_usage'],
    ];

    protected $signature = 'billing:billium-installation-passport
        {--evidence= : JSON from the same isolated copy with scope and owner counts}
        {--output= : New private JSON file including the full opaque token registry}';

    protected $description = 'Inventory the 39cf0ef4 installation without issuing or re-signing receipts';

    public function handle(EdufyBilliumRustConfig $config): int
    {
        $path = $this->option('output');
        $source = $this->option('evidence');
        if (! is_string($path) || $path === '' || str_contains($path, '://')
            || ($source !== null && (! is_string($source) || ! is_file($source)))) {
            $this->error('Supply a new local --output path and, optionally, a local --evidence file.');

            return self::INVALID;
        }
        $scope = ['tenant_id' => $config->tenant, 'installation_ref' => config('billium.installation_ref'),
            'environment' => config('edufy-billing-host.environment')];
        if (! is_string($scope['installation_ref']) || $scope['installation_ref'] === '' || $config->tenant === ''
            || ! is_string($scope['environment']) || $scope['environment'] === '') {
            throw new RuntimeException('Missing installation scope');
        }
        $evidence = [];
        if (is_string($source)) {
            $input = json_decode((string) file_get_contents($source), true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($input) || ! is_array($input['scope'] ?? null)) {
                throw new RuntimeException('Invalid installation evidence');
            }
            foreach ($scope as $field => $expected) {
                if (($input['scope'][$field] ?? null) !== $expected) {
                    throw new RuntimeException('Invalid installation evidence');
                }
            }
            foreach (self::CHECKS as $facts) {
                foreach ($facts as $fact) {
                    $evidence[$fact] = $input[$fact] ?? null;
                }
            }
        }
        $connection = config('billium.connection');
        if (! is_string($connection) || $connection === '') {
            throw new RuntimeException('Missing Billium connection');
        }
        $db = DB::connection($connection);
        $passport = $db->transaction(function () use ($db, $scope, $evidence): array {
            // row_security=off raises on filtered reads. A seller-scoped view must
            // never be mistaken for an empty installation.
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $db->statement('SET LOCAL row_security = off');

            return $this->snapshot($db, $scope, $evidence);
        });

        $mask = umask(0077);
        try {
            $file = fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($file === false) {
            throw new RuntimeException('Cannot create private passport');
        }
        try {
            $json = json_encode($passport, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            if (fwrite($file, $json) !== strlen($json) || ! fflush($file)) {
                throw new RuntimeException('Incomplete passport');
            }
        } finally {
            fclose($file);
        }
        if ($passport['unresolved_tokens'] !== 0 || ! $passport['inventory_complete']) {
            $this->error($passport['unresolved_tokens'] !== 0 ? self::UNRESOLVED : 'Incomplete installation inventory');

            return self::FAILURE;
        }
        $this->info($passport['clean_install'] ? 'CLEAN_INSTALL' : 'HISTORY_REQUIRED');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, string>  $scope
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    private function snapshot(Connection $db, array $scope, array $evidence): array
    {
        $migrations = [];
        foreach ([...(new BilliumSchemaSetProvider)->sets(), ...(new ExecutionSchemaSetProvider)->sets()] as $set) {
            foreach (glob($set->path.'/*.php') ?: [] as $file) {
                $migrations[basename($file)] = hash_file('sha256', $file) ?: throw new RuntimeException('Unreadable migration');
            }
        }
        ksort($migrations);
        $ddl = $db->select(<<<'SQL'
            SELECT c.relname AS name, c.relrowsecurity AS rls, c.relforcerowsecurity AS force_rls,
                (SELECT json_agg(json_build_object('name', a.attname, 'type', format_type(a.atttypid, a.atttypmod),
                    'not_null', a.attnotnull, 'default', pg_get_expr(d.adbin, d.adrelid)) ORDER BY a.attnum)
                 FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum
                 WHERE a.attrelid=c.oid AND a.attnum>0 AND NOT a.attisdropped) AS columns,
                ARRAY(SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid=c.oid ORDER BY conname) AS constraints,
                ARRAY(SELECT pg_get_indexdef(indexrelid) FROM pg_index WHERE indrelid=c.oid ORDER BY 1) AS indexes,
                (SELECT json_agg(p ORDER BY policyname) FROM pg_policies p
                 WHERE p.schemaname='commerce' AND p.tablename=c.relname) AS policies
            FROM pg_class c WHERE c.relnamespace='commerce'::regnamespace AND c.relkind IN ('r','p')
                AND NOT c.relispartition AND c.relname ~ '^(bil_|billium_|trf_|cllm_|mkt_|cmz_)'
            ORDER BY c.relname
            SQL);
        $counts = $tokens = [];
        $unresolved = 0;
        foreach ($ddl as $table) {
            if (! $table instanceof \stdClass || ! is_string($table->name) || ! preg_match('/^[a-z0-9_]+$/D', $table->name)) {
                throw new RuntimeException('Unexpected commerce identifier');
            }
            $name = $table->name;
            $rows = $db->table('commerce.'.$name);
            $counts[$name] = $rows->count();
            if ($counts[$name] === 0 || (! str_starts_with($name, 'bil_') && $name !== 'billium_idempotency_receipt')) {
                continue;
            }
            // The 39cf ReceiptStore indexes result.body.receiptRef. Preserve the
            // original command key, even when two sellers retained identical bytes.
            if ($name === 'billium_idempotency_receipt') {
                $rows->selectRaw("seller_ref, environment, command_key,
                    financial_scope->>'installationRef' as installation_ref,
                    result #>> '{body,receiptRef}' as receipt_ref")->orderBy('id');
            } else {
                $rows->from('commerce.'.$name, 'source_row')->selectRaw('to_jsonb(source_row) AS payload');
            }
            foreach ($rows->cursor() as $row) {
                $data = (array) $row;
                if ($name !== 'billium_idempotency_receipt') {
                    if (! is_string($data['payload'] ?? null)) {
                        throw new RuntimeException('Missing Edufy payload');
                    }
                    $data = json_decode($data['payload'], true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                    if (! is_array($data)) {
                        throw new RuntimeException('Invalid Edufy payload');
                    }
                }
                foreach (self::tokens($data, $scope, $name) as $token) {
                    if ($token['command_key'] === null || $token['scope']['seller_ref'] === null) {
                        $unresolved++;
                    }
                    $tokens[] = $token;
                }
            }
        }
        $expected = [];
        $groups = config('edufy-billing-host.rls.scope_groups');
        if (! is_array($groups)) {
            throw new RuntimeException('Missing Billium schema groups');
        }
        foreach ($groups as $group) {
            if (! is_array($group)) {
                throw new RuntimeException('Invalid Billium schema group');
            }
            $tables = $group['tables'] ?? (is_array($group['parents'] ?? null) ? array_keys($group['parents']) : []);
            if (! is_array($tables)) {
                throw new RuntimeException('Invalid Billium schema inventory');
            }
            foreach ($tables as $tableName) {
                if (! is_string($tableName)) {
                    throw new RuntimeException('Invalid Billium table name');
                }
                $expected[$tableName] = $tableName;
            }
        }
        $missing = array_diff([...$expected, 'bil_payment_webhooks', 'bil_payments', 'trf_reservations'], array_keys($counts));
        $complete = count($expected) === 152 && count(preg_grep('/^billium_/', array_keys($counts)) ?: []) === 152
            && count($migrations) === 30 && $missing === [];
        $checks = self::checks($counts, $evidence, count($tokens));

        return [
            'scope' => $scope, 'php_version' => PHP_VERSION, 'source_revision' => '39cf0ef4',
            'modules' => config('billium.modules'), 'engine' => config('billium_rust.engine'),
            'hash_profiles' => self::PROFILES, 'migration_sha256' => $migrations,
            'ddl' => $ddl, 'table_counts' => $counts, 'missing_tables' => array_values($missing),
            'inventory_complete' => $complete, 'checks' => $checks,
            'clean_install' => $complete && ! in_array(false, array_column($checks, 'empty'), true),
            'unresolved_tokens' => $unresolved, 'opaque_token_count' => count($tokens), 'opaque_tokens' => $tokens,
        ];
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, mixed>  $evidence
     * @return array<string, array{facts:array<string, mixed>, rows:int, empty:bool}>
     */
    public static function checks(array $counts, array $evidence, int $tokenCount): array
    {
        $checks = [];
        foreach (self::CHECKS as $check => $owners) {
            $facts = [];
            foreach ($owners as $key) {
                $facts[$key] = $evidence[$key] ?? null;
            }
            $checks[$check] = ['facts' => $facts, 'rows' => 0, 'empty' => array_filter($facts, static fn ($n) => $n !== 0) === []];
        }
        foreach ($counts as $table => $count) {
            $check = match (true) {
                (bool) preg_match('/document|vaulter|series|archive/', $table) => 'documents',
                (bool) preg_match('/webhook|callback|payment|refund|execution|fiscal|provider|bank/', $table) => 'external_bindings',
                (bool) preg_match('/receipt|idempotency|opaque/', $table) => 'keys_and_receipts',
                (bool) preg_match('/outbox|inbox|feed|cursor|job|command|schedule|acquisition/', $table) => 'in_flight',
                (bool) preg_match('/^trf_|^cllm_|consent|entitlement|usage|grant|reservation|quota/', $table) => 'rights_and_usage',
                default => 'obligations', // Unclassified history cannot qualify as empty.
            };
            $checks[$check]['rows'] += $count;
            if ($count !== 0) {
                $checks[$check]['empty'] = false;
            }
        }
        if ($tokenCount !== 0) {
            $checks['keys_and_receipts']['empty'] = false;
        }

        return $checks;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, string|null>  $scope
     * @return iterable<array{scope:array<string, string|null>, token:string, command_key:?string, opaque_digest:string, source_table:string, hash_profile:string}>
     */
    public static function tokens(array $data, array $scope, string $table, ?string $key = null, string $profile = self::LEGACY): iterable
    {
        foreach (['tenant_id' => 'tenantId', 'installation_ref' => 'installationRef', 'environment' => 'environment',
            'seller_ref' => 'sellerRef'] as $name => $alias) {
            $coordinate = $data[$name] ?? $data[$alias] ?? $scope[$name] ?? null;
            if ($coordinate !== null && (! is_string($coordinate) || trim($coordinate) === '')) {
                throw new RuntimeException(self::UNRESOLVED);
            }
            $scope[$name] = $coordinate;
        }
        $profile = $data['hash_profile'] ?? $data['hashProfile'] ?? $profile;
        $key = $data['command_key'] ?? $data['commandKey'] ?? $data['idempotency_key'] ?? $key;
        if (! is_string($profile) || ($key !== null && ! is_string($key))) {
            throw new RuntimeException(self::UNRESOLVED);
        }
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                yield from self::tokens($value, $scope, $table, $key, $profile);

                continue;
            }
            $field = strtolower(str_replace('_', '', (string) $field));
            if ($value === null || (! in_array($field, ['receiptref', 'billiumreceiptref', 'opaquetoken', 'opaque',
                'opaquereceipttoken', 'receipttoken', 'opaquereceipt', 'billiumopaquetoken', 'receiptopaque'], true)
                && ! ($field === 'token' && in_array($table, ['bil_receipt_store', 'bil_receipts'], true)))) {
                continue;
            }
            if (! is_string($value) || $value === '' || ! isset(self::PROFILES[$profile])) {
                throw new RuntimeException(self::UNRESOLVED);
            }
            yield ['scope' => $scope, 'token' => $value, 'command_key' => $key === '' ? null : $key,
                'opaque_digest' => 'sha256:'.hash('sha256', $value), 'source_table' => $table, 'hash_profile' => $profile];
        }
    }
}
