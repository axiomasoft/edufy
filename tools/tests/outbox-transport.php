<?php

declare(strict_types=1);

/**
 * Owner-local transport proof on a disposable database provisioned by tools/bin/db.
 * Run only via tools/tests/outbox-transport.sh (TEST_RUN_ID, EDUFY_DB_*, no dev DSN).
 */
$database = getenv('EDUFY_DB_DATABASE') ?: '';
$run = getenv('TEST_RUN_ID') ?: '';
if ($run === '' || ! str_contains($database, preg_replace('/[^a-z0-9_]/', '_', strtolower($run)) ?? $run)) {
    fwrite(STDERR, "outbox-transport: TEST_RUN_ID must be part of EDUFY_DB_DATABASE\n");
    exit(2);
}
if ((getenv('EDUFY_DB_DISPOSABLE') ?: '') !== '1') {
    fwrite(STDERR, "outbox-transport: EDUFY_DB_DISPOSABLE=1 is required\n");
    exit(2);
}

$host = getenv('EDUFY_DB_HOST') ?: '';
$port = getenv('EDUFY_DB_PORT') ?: '5432';
$pass = static function (string $role): string {
    $value = getenv('EDUFY_DB_PASSWORD_'.strtoupper($role));
    if (! is_string($value) || $value === '') {
        fwrite(STDERR, "outbox-transport: missing password for {$role}\n");
        exit(2);
    }

    return $value;
};
$pdo = static function (string $user, string $password) use ($host, $port, $database): PDO {
    $connection = new PDO("pgsql:host={$host};port={$port};dbname={$database}", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $connection->exec('SET search_path TO '.explode('_', $user, 2)[0]);

    return $connection;
};

$failed = 0;
$check = static function (bool $ok, string $name) use (&$failed): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$name."\n";
    if (! $ok) {
        $failed++;
    }
};

$school = $pdo('school_runtime', $pass('school_runtime'));
$notifications = $pdo('notifications_runtime', $pass('notifications_runtime'));
$admin = new PDO("pgsql:host={$host};port={$port};dbname={$database}", getenv('EDUFY_DB_ADMIN_USER') ?: '', getenv('EDUFY_DB_ADMIN_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$id = '11111111-1111-7111-8111-111111111111';

$school->beginTransaction();
$school->exec("INSERT INTO carrier_outbox (id, name, schema_version, owner_module, actor_type, actor_id, payload, occurred_at, next_attempt_at, created_at, updated_at) VALUES ('{$id}', 'journal.mark.published', 1, 'journal', 'system', NULL, '{}', now(), now(), now(), now())");
$school->exec("INSERT INTO carrier_audit (actor_id, action, access_kind, created_at) VALUES (NULL, 'transport.rollback', 'write', now())");
$school->rollBack();
$left = (int) $school->query("SELECT (SELECT count(*) FROM school.carrier_outbox WHERE id = '{$id}') + (SELECT count(*) FROM school.carrier_audit WHERE action = 'transport.rollback')")->fetchColumn();
$check($left === 0, 'rollback removes carrier_outbox and carrier_audit');

$event = '22222222-2222-7222-8222-222222222222';
$school->exec("INSERT INTO carrier_outbox (id, name, schema_version, owner_module, actor_type, actor_id, payload, occurred_at, status, next_attempt_at, created_at, updated_at) VALUES ('{$event}', 'journal.mark.published', 1, 'journal', 'system', NULL, '{}', now(), 'pending', now(), now(), now())");
$before = (int) $admin->query('SELECT count(*) FROM integration.publications')->fetchColumn();
$check($before === 0, 'crash before append leaves zero publications');
$created = $school->query("SELECT integration.appendevt('journal', '{$event}', 'journal.mark.published', 1, ARRAY['notify.route_event'])")->fetchColumn();
$check($created === true || $created === 't' || $created === '1', 'first append creates the publication');
$school->exec('UPDATE carrier_outbox SET relayed_at = NULL WHERE id = \''.$event.'\'');
$again = $school->query("SELECT integration.appendevt('journal', '{$event}', 'journal.mark.published', 1, ARRAY['notify.route_event','extra.subscriber'])")->fetchColumn();
$pubs = (int) $admin->query("SELECT count(*) FROM integration.publications WHERE event_id = '{$event}'")->fetchColumn();
$dels = (int) $admin->query("SELECT count(*) FROM integration.deliveries WHERE event_id = '{$event}'")->fetchColumn();
$check(($again === false || $again === 'f' || $again === '') && $pubs === 1 && $dels === 1, 'crash after append does not create a second delivery');

$only = $admin->query("SELECT consumer_key FROM integration.deliveries WHERE event_id = '{$event}' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
$check($only === ['notify.route_event'], 'pinned recipient set ignores a subscriber added later');

$school->exec("SELECT integration.retirerecipient('journal', 'journal.mark.published', 1, 'notify.route_event')");
$still = (int) $admin->query("SELECT count(*) FROM integration.deliveries WHERE event_id = '{$event}' AND consumer_key = 'notify.route_event'")->fetchColumn();
$later = '33333333-3333-7333-8333-333333333333';
$school->exec("SELECT integration.appendevt('journal', '{$later}', 'journal.mark.published', 1, ARRAY['notify.route_event'])");
$laterKeys = $admin->query("SELECT consumer_key FROM integration.deliveries WHERE event_id = '{$later}'")->fetchAll(PDO::FETCH_COLUMN);
$check($still === 1 && $laterKeys === [], 'retire keeps the old delivery and omits the key on the next event');

$notifications->exec("SELECT integration.regconsumer('notify.route_event')");
$denied = false;
$state = '';
try {
    $school->query("SELECT * FROM integration.claimdelivery('notify.route_event')");
} catch (PDOException $error) {
    $denied = true;
    $state = (string) ($error->errorInfo[0] ?? '');
}
$check($denied && $state === '42501', 'unassigned school_runtime claim is SQLSTATE 42501');
$claimed = $notifications->query("SELECT event_id::text FROM integration.claimdelivery('notify.route_event')")->fetchAll(PDO::FETCH_COLUMN);
$check(in_array($event, $claimed, true), 'registered notifications_runtime can claim its delivery');

$consumer = 'notify.trace_transport';
$notifications->exec("SELECT integration.regconsumer('{$consumer}')");
$appendLegacy = "SELECT integration.appendevt('journal', ?::uuid, 'journal.trace_transport', 1, ARRAY['{$consumer}'], '{}'::jsonb, NULL, NULL, now(), 'system', NULL, ?::uuid, ?::boolean";
$append13 = $school->prepare($appendLegacy.')');
$append14 = $school->prepare($appendLegacy.', ?::text)');
$claimTrace = $notifications->prepare('SELECT event_id::text, lease_token::text FROM integration.claimdelivery(?)');
$lockTrace = $notifications->prepare('SELECT traceparent FROM integration.lockdelivery(?::uuid, ?, ?::uuid)');
$ackTrace = $notifications->prepare("SELECT integration.ackdelivery(?::uuid, ?, ?::uuid, 'applied')");
$publication = $admin->prepare('SELECT traceparent, payload::text FROM integration.publications WHERE event_id = ?::uuid');
$validTraceparent = '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01';
$cases = [
    'valid traceparent' => [$validTraceparent, $validTraceparent, true],
    'malformed traceparent' => ['not-a-trace', null, true],
    'zero trace ID' => ['00-00000000000000000000000000000000-bbbbbbbbbbbbbbbb-01', null, true],
    'zero span ID' => ['00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-0000000000000000-01', null, true],
    'null traceparent' => [null, null, true],
    'legacy 13-argument append' => [null, null, false],
];
$sequence = 0;
foreach ($cases as $label => [$traceparent, $expected, $useTrace]) {
    $eventId = sprintf('44444444-4444-7444-8444-%012d', ++$sequence);
    $bindings = $expected === null ? [$eventId, $id, 'false'] : [$eventId, null, 'true'];
    $append = $useTrace ? $append14 : $append13;
    $append->execute($useTrace ? [...$bindings, $traceparent] : $bindings);
    $check($append->fetchColumn() === true, "{$label} creates a publication");
    if ($expected !== null) {
        $append14->execute([...$bindings, '00-cccccccccccccccccccccccccccccccc-dddddddddddddddd-00']);
        $check($append14->fetchColumn() === false, 'duplicate append cannot replace trace metadata');
    }
    $publication->execute([$eventId]);
    $check($publication->fetch(PDO::FETCH_ASSOC) === ['traceparent' => $expected, 'payload' => '{}'], "{$label} is stored separately from payload");
    $claimTrace->execute([$consumer]);
    $claim = $claimTrace->fetch(PDO::FETCH_ASSOC);
    $check(($claim['event_id'] ?? null) === $eventId, "{$label} is claimable");
    if ($claim !== false) {
        $lockTrace->execute([$eventId, $consumer, $claim['lease_token']]);
        $check($lockTrace->fetch(PDO::FETCH_ASSOC) === ['traceparent' => $expected], "{$label} is returned by lockdelivery");
        $ackTrace->execute([$eventId, $consumer, $claim['lease_token']]);
    }
}

echo 'outbox-transport: '.($failed === 0 ? 'ok' : "{$failed} failed")."\n";
exit($failed === 0 ? 0 : 1);
