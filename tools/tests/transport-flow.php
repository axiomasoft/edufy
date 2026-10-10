<?php

declare(strict_types=1);

/*
 * B1.1 transport semantics of the technical schema `integration` under the REAL LOGINs of a provisioned disposable
 * PostgreSQL 16 (run by tools/tests/db-clean-install.sh as C12, after `tools/bin/db transport-publish`):
 *   producer append is idempotent on (producer, event_id) (crash after append / duplicate publish = no second delivery),
 *   an envelope mismatch and a foreign producer are refused, a consumer is denied the claim of an unassigned key,
 *   a new subscriber does not change the pinned recipients of old events (explicit backfill only), a retired subscriber
 *   drains or is tombstoned, ack/retry are fenced by the lease token.
 * The admin connection is the test oracle only (reads integration tables); every transport call runs as its LOGIN.
 * The catalog it publishes ends equal to the repository catalog (as a newer version). Exit 0 all passed, 1 failure.
 */

$host = getenv('EDUFY_DB_HOST') ?: exit("EDUFY_DB_HOST required\n");
$port = getenv('EDUFY_DB_PORT') ?: '5432';
$database = getenv('EDUFY_DB_DATABASE') ?: exit("EDUFY_DB_DATABASE required\n");
getenv('EDUFY_DB_DISPOSABLE') === '1' || exit("transport-flow: only on a disposable database (EDUFY_DB_DISPOSABLE=1)\n");

$connect = static function (string $user, string $passwordVar) use ($host, $port, $database): PDO {
    $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$database}", $user, (string) getenv($passwordVar));
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    return $pdo;
};
$login = static fn (string $role): PDO => $connect($role, 'EDUFY_DB_PASSWORD_'.strtoupper($role));
$admin = $connect((string) getenv('EDUFY_DB_ADMIN_USER'), 'EDUFY_DB_ADMIN_PASSWORD');

$pass = 0;
$fail = 0;
$check = static function (bool $ok, string $label, string $detail = '') use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ').$label.($ok || $detail === '' ? '' : " ({$detail})")."\n";
};
$state = static function (PDO $db, string $sql, array $bind = []): ?string {
    try {
        $st = $db->prepare($sql);
        $st->execute($bind);
        $st->fetchAll();

        return null;
    } catch (PDOException $e) {
        return (string) $e->getCode();
    }
};
$one = static function (PDO $db, string $sql, array $bind = []): mixed {
    $st = $db->prepare($sql);
    $st->execute($bind);

    return $st->fetchColumn();
};
$uuid = static function (): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0F) | 0x70);
    $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
};

// The published repository catalog (latest version) and one school-produced event with recipients.
$current = (int) $one($admin, 'SELECT max(version) FROM integration.int_catalog_versions');
$check($current > 0, 'a catalog is published before the flow');
$catalog = ['events' => [], 'subscriptions' => []];
foreach ($admin->query("SELECT name, schema_version AS version, producer FROM integration.int_catalog_events WHERE version = {$current} ORDER BY name, schema_version") as $r) {
    $catalog['events'][] = ['name' => $r['name'], 'version' => (int) $r['version'], 'producer' => $r['producer']];
}
foreach ($admin->query("SELECT name, schema_version AS version, consumer_service, consumer_key FROM integration.int_catalog_subscriptions WHERE version = {$current} ORDER BY name, schema_version, consumer_key") as $r) {
    $catalog['subscriptions'][] = ['name' => $r['name'], 'version' => (int) $r['version'], 'consumer_service' => $r['consumer_service'], 'consumer_key' => $r['consumer_key']];
}
$event = $admin->query("SELECT e.name, e.schema_version FROM integration.int_catalog_events e WHERE e.version = {$current} AND e.producer = 'school'
    AND EXISTS (SELECT 1 FROM integration.int_catalog_subscriptions s WHERE s.version = e.version AND s.name = e.name AND s.schema_version = e.schema_version AND s.consumer_service = 'notifications')
    ORDER BY e.name LIMIT 1")->fetch() ?: exit("transport-flow: no school event with a notifications recipient in the catalog\n");
[$name, $v] = [$event['name'], (int) $event['schema_version']];
$recipients = $admin->query("SELECT consumer_key FROM integration.int_catalog_subscriptions WHERE version = {$current} AND name = ".$admin->quote($name)." AND schema_version = {$v} ORDER BY consumer_key")->fetchAll(PDO::FETCH_COLUMN);
$notifyKey = (string) $one($admin, "SELECT consumer_key FROM integration.int_catalog_subscriptions WHERE version = {$current} AND name = ? AND schema_version = ? AND consumer_service = 'notifications' ORDER BY consumer_key LIMIT 1", [$name, $v]);
echo "event {$name}/v{$v}: recipients ".implode(',', $recipients)." (catalog v{$current})\n";

$school = $login('school_runtime');
$academy = $login('academy_runtime');
$notifications = $login('notifications_runtime');
$learning = $login('learning_runtime');
$platform = $login('platform_maintenance');
$schoolId = $uuid();
$envelope = static fn (string $id, string $producer = 'school'): string => json_encode(['event_id' => $id, 'name' => $name, 'version' => $v,
    'producer' => $producer, 'occurred_at' => gmdate('Y-m-d\TH:i:s.000000\Z'), 'correlation_id' => null, 'causation_id' => null,
    'scope' => ['type' => 'school', 'owner' => $producer, 'id' => $schoolId, 'purpose' => 'event.delivery'], 'aggregate_id' => null,
    'revision' => null, 'payload' => []], JSON_THROW_ON_ERROR);
$append = 'SELECT integration.int_append(?::uuid, ?, ?, ?::uuid, ?::jsonb)';
$deliveries = static fn (string $id): int => (int) $one($admin, 'SELECT count(*) FROM integration.int_deliveries WHERE event_id = ?', [$id]);

// 1. append + idempotency (relay crash after append before the owner mark, duplicate publish)
$e1 = $uuid();
$v1 = (int) $one($school, $append, [$e1, $name, $v, $schoolId, $envelope($e1)]);
$check($v1 === $current && $deliveries($e1) === count($recipients), 'append pins the current catalog version and its recipient set', "v{$v1}, ".$deliveries($e1).' deliveries');
$again = (int) $one($school, $append, [$e1, $name, $v, $schoolId, $envelope($e1)]);
$check($again === $v1 && $deliveries($e1) === count($recipients) && (int) $one($admin, 'SELECT count(*) FROM integration.int_events WHERE event_id = ?', [$e1]) === 1,
    'a repeated append (crash between append and mark / duplicate publish) creates no second event or delivery');
$check($state($school, $append, [$uuid(), $name, $v, $schoolId, $envelope($e1)]) === '22023', 'an envelope that does not match the appended event is refused (22023)');
$e2 = $uuid();
$check($state($academy, $append, [$e2, $name, $v, $schoolId, $envelope($e2, 'academy')]) === '42501', 'a foreign producer cannot append the event (42501)');
$check($state($school, 'SELECT * FROM integration.int_claim(?, 10, 30)', [$notifyKey]) === '42501', "school_runtime cannot claim {$notifyKey} (assigned to notifications) (42501)");
$check($state($school, 'SELECT * FROM integration.int_claim(?, 10, 30)', ['b11probe.never_assigned']) === '42501', 'an unassigned consumer key is denied (42501)');

// 2. claim / ack / retry fenced by the lease token
$claimed = $notifications->prepare('SELECT * FROM integration.int_claim(?, 50, 30)');
$claimed->execute([$notifyKey]);
$rows = array_values(array_filter($claimed->fetchAll(), static fn (array $r): bool => $r['event_id'] === $e1));
$check(count($rows) === 1 && json_decode($rows[0]['envelope'], true)['event_id'] === $e1, 'notifications claims exactly its delivery of the event');
$delivery = (int) ($rows[0]['delivery_id'] ?? 0);
$token = (string) ($rows[0]['lease_token'] ?? '');
$check($one($notifications, 'SELECT integration.int_ack(?, ?::uuid)', [$delivery, $uuid()]) === false, 'ack with a foreign lease token is fenced (false)');
$check($one($academy, 'SELECT integration.int_ack(?, ?::uuid)', [$delivery, $token]) === false, 'another service cannot ack the delivery (false)');
$check($one($notifications, 'SELECT integration.int_retry(?, ?::uuid, 0, ?)', [$delivery, $token, 'Probe']) === true, 'retry returns the leased delivery to pending');
$claimed->execute([$notifyKey]);
$rows = array_values(array_filter($claimed->fetchAll(), static fn (array $r): bool => $r['event_id'] === $e1));
$check(count($rows) === 1 && (int) $rows[0]['attempts'] === 2, 'the retried delivery is claimed again (attempts 2)');
$check($one($notifications, 'SELECT integration.int_ack(?, ?::uuid)', [(int) $rows[0]['delivery_id'], (string) $rows[0]['lease_token']]) === true, 'ack completes the delivery');
$claimed->execute([$notifyKey]);
$check(array_filter($claimed->fetchAll(), static fn (array $r): bool => $r['event_id'] === $e1) === [], 'a completed delivery is never claimed again');

// 3. new subscriber: old pinned events keep their recipients; new events get it; explicit backfill
$publish = static fn (array $c): int => (int) $one($platform, 'SELECT integration.int_publish_catalog(?::jsonb)', [json_encode($c, JSON_THROW_ON_ERROR)]);
$withProbe = $catalog;
$withProbe['subscriptions'][] = ['name' => $name, 'version' => $v, 'consumer_service' => 'learning', 'consumer_key' => 'b11probe.transport'];
$t0 = (string) $one($admin, 'SELECT now()');
$v2 = $publish($withProbe);
$check($v2 === $current + 1, 'a changed catalog is a new version', "v{$v2}");
$check($publish($withProbe) === $v2, 're-publishing the current catalog is idempotent');
$check($deliveries($e1) === count($recipients), 'a new subscriber does not change the recipients pinned for an old event');
$e3 = $uuid();
$check((int) $one($school, $append, [$e3, $name, $v, $schoolId, $envelope($e3)]) === $v2 && $deliveries($e3) === count($recipients) + 1, 'a new event pins the new version with the new subscriber');
$check($state($school, 'SELECT integration.int_backfill(?, ?::timestamptz)', ['b11probe.transport', $t0]) === '42501', 'backfill is reserved to platform_maintenance (42501)');
$check((int) $one($platform, 'SELECT integration.int_backfill(?, ?::timestamptz)', ['b11probe.transport', '-infinity']) >= 1 && $deliveries($e1) === count($recipients) + 1, 'explicit backfill adds the new subscriber to old events');
$probe = $learning->prepare('SELECT * FROM integration.int_claim(?, 50, 30)');
$probe->execute(['b11probe.transport']);
$probeRows = array_values(array_filter($probe->fetchAll(), static fn (array $r): bool => in_array($r['event_id'], [$e1, $e3], true)));
$check(count($probeRows) === 2, 'the new subscriber claims its pinned + backfilled deliveries');

// 4. retirement: the old catalog again (newer version); the retired consumer drains, then is tombstoned
$check($state($platform, 'SELECT integration.int_tombstone(?)', ['b11probe.transport']) === '55000', 'a subscribed consumer cannot be tombstoned (55000)');
$v3 = $publish($catalog);
$check($v3 === $v2 + 1, 're-publishing an older catalog is a new current version (retirement)', "v{$v3}");
$e4 = $uuid();
$one($school, $append, [$e4, $name, $v, $schoolId, $envelope($e4)]);
$check($deliveries($e4) === count($recipients), 'an event after the retirement has no delivery for the retired consumer');
$check($one($learning, 'SELECT integration.int_ack(?, ?::uuid)', [(int) $probeRows[0]['delivery_id'], (string) $probeRows[0]['lease_token']]) === true, 'the retired consumer still drains (ack of a pinned delivery)');
$tomb = (int) $one($platform, 'SELECT integration.int_tombstone(?)', ['b11probe.transport']);
$check($tomb === 1 && (int) $one($admin, "SELECT count(*) FROM integration.int_deliveries WHERE consumer_key = 'b11probe.transport' AND status = 'tombstoned'") === 1, 'tombstone closes the undelivered deliveries of the retired consumer', "{$tomb}");
$check($state($school, 'SELECT integration.int_publish_catalog(?::jsonb)', [json_encode($catalog)]) === '42501', 'a runtime LOGIN cannot publish a catalog (42501)');

echo "transport-flow: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
