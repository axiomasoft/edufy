<?php

declare(strict_types=1);

/** Technical sender-authority proof under an actual owner LOGIN on the canonical clean-install database. */
$run = getenv('TEST_RUN_ID');
$database = getenv('DB_DATABASE');
if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($run) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $run) !== 1
    || $database !== 'edufy_clean_'.$run || getenv('DB_USERNAME') !== 'ai_runtime' || getenv('DB_URL')) {
    throw new RuntimeException('Producer identity proof requires the run-owned clean-install database and ai_runtime.');
}
$db = new PDO('pgsql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.$database,
    getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$marker = $db->query("SELECT shobj_description(oid, 'pg_database') FROM pg_database WHERE datname = current_database()")->fetchColumn();
if ($marker !== 'edufy-test-run:'.$run) {
    throw new RuntimeException('Producer identity proof database marker mismatch.');
}
$sequence = 1;
$append = static function (int $arity, string $producer, string $name) use ($db, &$sequence): void {
    $id = sprintf('01920000-0000-7000-8000-%012x', 0xFACE0000 + $sequence++);
    $sql = 'SELECT integration.appendevt(?::text, ?::uuid, ?::text, 1, ARRAY[]::text[]';
    $values = [$producer, $id, $name];
    if ($arity >= 12) {
        $sql .= ", '{}'::jsonb, NULL, NULL, now(), 'system', NULL, '01920000-0000-7000-8000-000000000001'::uuid";
    }
    if ($arity === 13) {
        $sql .= ', false';
    }
    $db->prepare($sql.')')->execute($values);
};
$refuse = static function (Closure $operation, string $description): void {
    try {
        $operation();
    } catch (PDOException $error) {
        if (($error->errorInfo[0] ?? null) === '42501') {
            return;
        }
        throw $error;
    }
    throw new RuntimeException('Sender authority violation: '.$description);
};
$legacyId = '01920000-0000-7000-8000-0000faceffff';
$legacyAppend = "SELECT integration.appendevt('aicore', ?::uuid, 'aicore.producer_identity_legacy', 1,
    ARRAY['aicore.producer_identity_fixture']::text[], '{}'::jsonb, NULL, NULL, now(), 'system', NULL,
    '01920000-0000-7000-8000-000000000001'::uuid, false)";
if (($argv[1] ?? null) === 'legacy') {
    $duplicate = $db->prepare($legacyAppend);
    $duplicate->execute([$legacyId]);
    if ($duplicate->fetchColumn() !== false) {
        throw new RuntimeException('Legacy duplicate replaced its original publication.');
    }
    $claim = $db->query("SELECT * FROM integration.claimdelivery('aicore.producer_identity_fixture')")->fetch(PDO::FETCH_ASSOC);
    if (! is_array($claim) || $claim['event_id'] !== $legacyId) {
        throw new RuntimeException('Legacy publisher-proof fixture was not claimed.');
    }
    $locked = $db->prepare("SELECT * FROM integration.lockdelivery(?::uuid, 'aicore.producer_identity_fixture', ?::uuid)");
    $locked->execute([$legacyId, $claim['lease_token']]);
    if ($locked->fetchAll() !== []) {
        throw new RuntimeException('Unauthenticated legacy publication reached receiver authority.');
    }
    echo "producer-identity legacy: no handler authority or ACK; duplicate cannot upgrade publisher proof\n";
    exit(0);
}
foreach ([13, 12, 5] as $arity) {
    $refuse(fn () => $append($arity, 'notifications', 'notifications.producer_identity_fixture'), 'foreign producer accepted by '.$arity.'-argument append');
    $refuse(fn () => $append($arity, 'aicore', 'notifications.producer_identity_fixture'), 'foreign event name accepted by '.$arity.'-argument append');
    $append($arity, 'aicore', 'aicore.producer_identity_fixture');
}
$refuse(fn () => $db->query("SELECT integration.regconsumer('notify.producer_identity_fixture')"), 'foreign consumer registration accepted');
$refuse(fn () => $db->query("SELECT integration.retirerecipient('notifications', 'notifications.producer_identity_fixture', 1, 'ai.crisis_receipt')"), 'foreign producer retirement accepted');
$db->query("SELECT integration.regconsumer('aicore.producer_identity_fixture')");
$db->prepare($legacyAppend)->execute([$legacyId]);
echo "producer-identity: 8 foreign operations refused, 3 compatible sender ABIs and own consumer accepted\n";
