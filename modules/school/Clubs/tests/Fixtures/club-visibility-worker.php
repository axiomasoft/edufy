<?php

declare(strict_types=1);

/*
 * Concurrent writer of ClubVisibilityConcurrencyTest: an independent PostgreSQL connection of the school_runtime
 * LOGIN (credentials only in this process' environment). It writes the owner object exactly as the owner's own paths
 * do (query-builder style updates by id or by staff, linked staff identity changes) and reports every revision the
 * database returned. Coordination is by files only: ready -> go, held -> release.
 */

$input = json_decode($argv[1] ?? '', true, flags: JSON_THROW_ON_ERROR);
$pdo = new PDO(
    'pgsql:host='.getenv('CV_HOST').';port='.getenv('CV_PORT').';dbname='.getenv('CV_DATABASE').';application_name=edufy-club-visibility-'.$input['side'],
    (string) getenv('CV_USER'),
    (string) getenv('CV_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
);
$pdo->exec('SET lock_timeout = 15000');
$barrier = $input['barrier'];
$await = static function (string $file) use ($barrier): void {
    $deadline = microtime(true) + 20;
    while (! is_file($barrier.'.'.$file)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('barrier '.$file.' timed out');
        }
        usleep(2_000);
    }
};
$revisions = [];
$verification = $input['verification'];

switch ($input['mode']) {
    case 'race':
        touch($barrier.'.ready.'.$input['side']);
        $await('go');
        $owner = $pdo->prepare('UPDATE school.org_club_staff_verifications SET review_notes = ? WHERE id = ? RETURNING revision');
        $bulk = $pdo->prepare('UPDATE school.org_club_staff_verifications SET case_id = ? WHERE club_staff_id = ? RETURNING revision');
        $staff = $pdo->prepare('UPDATE school.org_club_staff SET user_id = ? WHERE id = ?');
        for ($i = 0; $i < $input['iterations']; $i++) {
            if ($input['kind'] === 'owner') {
                $owner->execute([$input['side'].'-'.$i, $verification]);
                $revisions[] = (int) $owner->fetchColumn();
            } elseif ($input['kind'] === 'bulk') {
                $bulk->execute([$input['side'].'-'.$i, $input['staff']]);
                $revisions[] = (int) $bulk->fetchColumn();
            } else {
                $staff->execute([$input['accounts'][$i % 2], $input['staff']]);
            }
        }
        break;
    case 'hold':
        $pdo->beginTransaction();
        $held = $pdo->prepare('UPDATE school.org_club_staff_verifications SET review_notes = ? WHERE id = ? RETURNING revision');
        $held->execute(['holder', $verification]);
        $revisions[] = (int) $held->fetchColumn();
        touch($barrier.'.held');
        $await('release');
        $pdo->commit();
        break;
    case 'blocked':
        $await('held');
        touch($barrier.'.starting');
        $blocked = $pdo->prepare('UPDATE school.org_club_staff_verifications SET review_notes = ? WHERE id = ? RETURNING revision');
        $blocked->execute(['waiter', $verification]);
        $revisions[] = (int) $blocked->fetchColumn();
        break;
    default:
        throw new RuntimeException('unknown mode');
}

echo json_encode(['side' => $input['side'], 'revisions' => $revisions], JSON_THROW_ON_ERROR);
