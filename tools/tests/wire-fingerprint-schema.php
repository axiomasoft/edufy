<?php

declare(strict_types=1);

// Use EDUFY_DB_{HOST,PORT,DATABASE,ADMIN_USER,ADMIN_PASSWORD} against a disposable,
// migrated owner-schema database. The admin must be able to assume the runtime LOGINs.

function expect(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

function insertRow(PDO $db, string $table, array $row, string $returning = ''): mixed
{
    $columns = implode(', ', array_keys($row));
    $parameters = implode(', ', array_fill(0, count($row), '?'));
    $query = $db->prepare("INSERT INTO {$table} ({$columns}) VALUES ({$parameters}){$returning}");
    $query->execute(array_values($row));

    return $returning === '' ? null : $query->fetchColumn();
}

function probeInsert(PDO $db, string $table, array $row, ?string $rejectedBy = null): void
{
    $db->exec('SAVEPOINT fingerprint_probe');
    try {
        $stored = insertRow($db, $table, $row, ' RETURNING input_hash');
        expect($rejectedBy === null, "{$table}: expected check violation from {$rejectedBy}");
        expect($stored === $row['input_hash'], "{$table}: stored fingerprint differs from the input");
    } catch (PDOException $error) {
        expect(
            $rejectedBy !== null && ($error->errorInfo[0] ?? null) === '23514'
                && str_contains($error->errorInfo[2] ?? '', '"'.$rejectedBy.'"'),
            "{$table}: unexpected insertion error: ".$error->getMessage(),
        );
    } finally {
        $db->exec('ROLLBACK TO SAVEPOINT fingerprint_probe');
        $db->exec('RELEASE SAVEPOINT fingerprint_probe');
    }
}

function fingerprintFixtures(PDO $db, string $table, string $legacy, int $retentionDays): array
{
    // All fixtures belong to the enclosing rollback. Generate fresh keys for every table.
    $id = $db->query('SELECT gen_random_uuid()')->fetchColumn();
    $operation = $db->query('SELECT gen_random_uuid()')->fetchColumn();
    $now = '2026-11-30 00:00:00+00';
    $retainUntil = gmdate('Y-m-d H:i:s', strtotime($now) + $retentionDays * 86400).'+00';
    $owner = strstr($table, '.', true);

    if (in_array($table, ['government.gov_vetting_approval_intents', 'platform.lifecycle_acknowledgements'], true)) {
        insertRow($db, 'identity.users', [
            'id' => $id, 'name' => 'Fingerprint probe', 'email' => "{$id}@example.invalid", 'password' => 'unused',
        ]);
    }

    $db->exec("SET LOCAL SESSION AUTHORIZATION {$owner}_runtime");
    $db->exec("SET LOCAL search_path = {$owner}, pg_catalog");
    $db->exec("SET LOCAL TIME ZONE 'UTC'");

    $admission = [
        'caller_service' => 'identity', 'operation_id' => $operation, 'authorization_binding' => 'fingerprint-probe',
        'created_at' => $now,
    ];

    switch ($table) {
        case 'ai.ai_run_request_admissions':
            return $admission + ['run_operation_id' => $id];
        case 'government.gov_vetting_approval_intents':
            return [
                'caller_service' => 'identity', 'operation_id' => $operation, 'actor_account_id' => $id,
                'verification_id' => $id, 'ministry_id' => $id, 'basis_revision' => 1, 'snapshot' => '{}',
                'approval' => '{}', 'file_version_ids' => json_encode([$id], JSON_THROW_ON_ERROR),
                'prepared_operation_id' => $id, 'prepare_input_hash' => $legacy, 'state' => 'prepare_unknown',
                'created_at' => $now, 'retain_until' => $retainUntil,
            ];
        case 'moderation.mod_wire_admissions':
            return $admission;
        case 'moderation.mod_held_review_admissions':
            return [
                'id' => $id, 'caller_service' => 'identity', 'command_id' => $operation, 'operation' => 'decide',
                'actor_id' => $id, 'target_tuple' => '{}', 'status' => 'admitted', 'created_at' => $now,
            ];
        case 'moderation.mod_held_review_decisions':
            insertRow($db, 'moderation.mod_held_content', [
                'id' => $id, 'surface' => 'fingerprint-probe', 'content_ref' => $id,
                'body' => 'probe', 'original_body' => 'probe', 'request_id' => $id,
            ]);
            insertRow($db, 'moderation.mod_prescreen_verdicts', [
                'id' => $id, 'owner' => 'identity', 'object_type' => 'probe', 'object_id' => $id,
                'object_revision' => 1, 'content_hash' => $legacy, 'policy_version' => 1,
                'source' => 'human', 'verdict' => 'hold',
            ]);

            return [
                'id' => $id, 'caller_service' => 'identity', 'command_id' => $operation, 'operation' => 'decide',
                'actor_id' => $id, 'owner' => 'identity', 'object_type' => 'probe', 'object_id' => $id,
                'object_revision' => 1, 'content_hash' => $legacy, 'prescreen_id' => $id, 'held_id' => $id,
                'policy_version' => 1, 'before_verdict_revision' => 1, 'after_verdict_revision' => 2,
                'disposition' => 'allow', 'authority_issuer' => 'probe', 'authority_policy_version' => '1',
                'authority_grant_version' => '1', 'authority_receipt_ref' => 'probe', 'receipt' => '{}',
                'committed_at' => $now,
            ];
        case 'notifications.notification_external_intents':
            return [
                'id' => $id, 'caller_service' => 'identity', 'operation_id' => $operation, 'delivery_key' => $id,
                'category' => 'probe', 'authorization_ref' => 'probe', 'visibility_revision' => 1,
                'purpose' => 'probe', 'purpose_version' => 1, 'recipient_ids' => '[]',
            ];
        case 'platform.lifecycle_acknowledgements':
            insertRow($db, 'platform.erasure_requests', [
                'id' => $id, 'subject_user_id' => $id, 'requested_by' => $id,
                'requested_at' => $now, 'sla_due_at' => $now,
            ]);
            insertRow($db, 'platform.lifecycle_commands', [
                'id' => $id, 'request_id' => $id, 'owner' => 'identity', 'version' => 1,
            ]);

            return [
                'id' => $id, 'request_id' => $id, 'command_id' => $id, 'owner' => 'identity', 'version' => 1,
                'disposition' => 'held', 'created_at' => $now,
            ];
        case 'platform.lifecycle_operations':
            return ['id' => $id, 'caller_service' => 'identity', 'operation_id' => $operation, 'response' => '{}', 'created_at' => $now];
        default:
            return $admission + ['http_status' => 200, 'response_body' => '{}', 'retain_until' => $retainUntil];
    }
}

function checkDefinition(PDO $db, string $table, string $constraint, string $predicate): void
{
    $query = $db->prepare(<<<'SQL'
        SELECT pg_get_constraintdef(oid)
        FROM pg_constraint
        WHERE conrelid = CAST(? AS regclass) AND conname = ? AND contype = 'c' AND convalidated
        SQL);
    $query->execute([$table, $constraint]);
    $definition = $query->fetchColumn();
    expect(is_string($definition) && str_contains($definition, $predicate), "{$table}: {$constraint} missing, unvalidated or changed");
}

function checkColumn(PDO $db, string $table, string $column, string $udtName, int $length, string $nullable): void
{
    [$schema, $name] = explode('.', $table);
    $query = $db->prepare(<<<'SQL'
        SELECT data_type, udt_schema, udt_name, character_maximum_length, is_nullable
        FROM information_schema.columns
        WHERE table_schema = ? AND table_name = ? AND column_name = ?
        SQL);
    $query->execute([$schema, $name, $column]);
    $info = $query->fetch(PDO::FETCH_ASSOC);
    $qualifiedColumn = "{$table}.{$column}";
    expect($info !== false, "{$qualifiedColumn}: column missing or not visible in information_schema.columns");
    $expectedType = "pg_catalog.{$udtName}";
    $actualType = "{$info['udt_schema']}.{$info['udt_name']}";
    $actualLength = $info['character_maximum_length'] ?? 'NULL';
    expect(
        $actualType === $expectedType && (int) $actualLength === $length && $info['is_nullable'] === $nullable,
        "{$qualifiedColumn}: expected {$expectedType}({$length}) with is_nullable={$nullable}, "
            ."got {$actualType} ({$info['data_type']}) with character_maximum_length={$actualLength}, is_nullable={$info['is_nullable']}",
    );
}

try {
    $database = getenv('EDUFY_DB_DATABASE');
    expect($database !== false && $database !== '', 'Set EDUFY_DB_DATABASE to a disposable migrated database');
    $host = getenv('EDUFY_DB_HOST') ?: '127.0.0.1';
    $port = getenv('EDUFY_DB_PORT') ?: '5432';
    $db = new PDO("pgsql:host={$host};port={$port};dbname={$database}",
        getenv('EDUFY_DB_ADMIN_USER') ?: null, getenv('EDUFY_DB_ADMIN_PASSWORD') ?: null,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin = $db->quote($db->query('SELECT session_user')->fetchColumn());

    $terminal = [
        'ai.ai_wire_commands' => ['ai_wire_commands_terminal', 30],
        'files.att_wire_commands' => ['att_wire_commands_terminal', 30],
        'government.gov_vetting_commands' => ['gov_vetting_command_terminal', 30],
        'identity.idt_wire_commands' => ['idt_wire_commands_terminal', 7],
        'moderation.mod_wire_commands' => ['mod_wire_commands_terminal', 7],
        'school.org_wire_commands' => ['org_wire_commands_terminal', 7],
    ];
    $formatOnly = [
        'ai.ai_run_request_admissions',
        'commerce.bil_wire_commands',
        'moderation.mod_wire_admissions',
        'moderation.mod_held_review_admissions',
        'moderation.mod_held_review_decisions',
        'notifications.ntf_wire_commands',
        'notifications.notification_external_intents',
        'platform.platform_wire_commands',
        'platform.lifecycle_acknowledgements',
        'platform.lifecycle_operations',
    ];
    $intent = 'government.gov_vetting_approval_intents';
    $targets = $terminal + [$intent => ['gov_vetting_intent_shape', 30]];
    foreach ($formatOnly as $table) {
        [, $name] = explode('.', $table);
        $targets[$table] = [$name.'_input_hash_format_check', 0];
    }

    $domainColumns = [
        ['commerce.bil_reservations', 'request_hash', 'bpchar', 'NO'],
        ['ai.ai_tasks', 'request_hash', 'varchar', 'YES'],
        ['files.att_prepared_attachments', 'consumed_request_hash', 'bpchar', 'YES'],
        [$intent, 'prepare_input_hash', 'bpchar', 'NO'],
        ['moderation.mod_held_review_decisions', 'content_hash', 'varchar', 'NO'],
    ];
    foreach ($domainColumns as [$table, $column, $udtName, $nullable]) {
        checkColumn($db, $table, $column, $udtName, 64, $nullable);
    }
    checkDefinition($db, 'ai.ai_tasks', 'ai_tasks_operation_pair', '^[0-9a-f]{64}$');
    checkDefinition($db, 'files.att_prepared_attachments', 'att_prepared_request_hash_hex', '^[0-9a-f]{64}$');
    checkDefinition($db, $intent, 'gov_vetting_intent_shape', '^[0-9a-f]{64}$');
    echo "PASS 5 independent hashes retain their original types, widths and nullability\n";

    $invalidRows = [
        $intent => ['gov_vetting_intent_shape', [
            ['caller_service' => 'commerce'], ['basis_revision' => -1], ['snapshot' => '[]'],
            ['approval' => '[]'], ['file_version_ids' => '{}'], ['file_version_ids' => '[]'],
            ['prepare_input_hash' => 'invalid-hash'], ['retain_until' => '2026-12-29 23:59:59+00'],
            ['state' => 'invalid'], ['state' => 'prepared'], ['state' => 'expired'], ['state' => 'approved'],
        ]],
        'commerce.bil_wire_commands' => ['bil_wire_commands_body', [['response_body' => '[]']]],
        'notifications.ntf_wire_commands' => ['ntf_wire_commands_body', [['response_body' => '[]']]],
        'platform.platform_wire_commands' => ['platform_wire_commands_body', [['response_body' => '[]']]],
        'platform.lifecycle_acknowledgements' => ['lifecycle_acknowledgements_disposition_check', [['disposition' => 'invalid']]],
        'moderation.mod_held_review_admissions' => ['mod_held_review_admissions_status_chk', [
            ['status' => 'invalid'], ['status' => 'committed'], ['operation' => 'invalid'],
        ]],
        'moderation.mod_held_review_decisions' => ['mod_held_review_decisions_domain_chk', [
            ['decision_kind' => 'invalid'], ['operation' => 'invalid'], ['disposition' => 'invalid'],
            ['after_verdict_revision' => 3], ['disposition' => 'reject'],
        ]],
    ];
    foreach ($terminal as $table => [$constraint]) {
        $invalidRows[$table] = [$constraint, [
            ['response_body' => '[]'], ['http_status' => 199], ['http_status' => 500],
            // The fixture retains until the exact minimum. Check a row one second below it.
            ['created_at' => '2026-11-30 00:00:01+00'],
        ]];
    }

    $legacy = str_repeat('a', 64);
    $versioned = 'jcs-sha256-v1:'.$legacy;
    $invalidHashes = ['invalid-hash', 'jcs-sha256-v2:'.$legacy, str_repeat('A', 64), 'jcs-sha256-v1:'.str_repeat('A', 64)];
    foreach ($targets as $table => [$constraint, $days]) {
        $nullable = $table === 'platform.lifecycle_acknowledgements';
        checkColumn($db, $table, 'input_hash', 'varchar', 96, $nullable ? 'YES' : 'NO');
        checkDefinition($db, $table, $constraint, '^([0-9a-f]{64}|jcs-sha256-v1:[0-9a-f]{64})$');
        $db->beginTransaction();
        try {
            $row = fingerprintFixtures($db, $table, $legacy, $days);
            probeInsert($db, $table, $row + ['input_hash' => $legacy]);
            probeInsert($db, $table, $row + ['input_hash' => $versioned]);
            if ($nullable) {
                probeInsert($db, $table, $row + ['input_hash' => null]);
            }
            foreach ($invalidHashes as $hash) {
                probeInsert($db, $table, $row + ['input_hash' => $hash], $constraint);
            }
            if (isset($invalidRows[$table])) {
                [$preserved, $overrides] = $invalidRows[$table];
                foreach ($overrides as $override) {
                    probeInsert($db, $table, $override + $row + ['input_hash' => $versioned], $preserved);
                }
            }
        } finally {
            $db->rollBack();
            $db->exec("SET SESSION AUTHORIZATION {$admin}");
        }
        echo "PASS {$table} column, validated CHECK and insert probes\n";
    }
    echo 'PASS '.count($targets)." fingerprint columns\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'wire-fingerprint-schema: '.$error->getMessage().PHP_EOL);
    exit(1);
}
