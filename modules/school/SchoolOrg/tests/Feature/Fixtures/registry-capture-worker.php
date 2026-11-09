<?php

declare(strict_types=1);

// Real runtime LOGIN. Credentials stay in the child environment and never enter evidence.
$input = json_decode((string) getenv('EDUFY_REGISTRY_CAPTURE_WORKER'), true, flags: JSON_THROW_ON_ERROR);
$pdo = null;
try {
    $c = $input['connection'];
    $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("SET search_path = school; SET statement_timeout = '25s'; SET lock_timeout = '20s'");
    $pdo->prepare("SELECT set_config('application_name', ?, false)")->execute(['registry-capture-'.$input['slot']]);
    $pdo->beginTransaction();
    $pdo->prepare($input['sql'])->execute($input['bindings']);
    $pdo->commit();
    echo json_encode($pdo->query('SELECT session_user AS login, epoch::text, cursor::text FROM school.org_school_capture_epoch')->fetch(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if ($pdo?->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, get_class($error).': registry capture worker failed ('.$error->getCode().')');
    exit(1);
}
