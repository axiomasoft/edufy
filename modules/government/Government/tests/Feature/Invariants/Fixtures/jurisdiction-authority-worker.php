<?php

declare(strict_types=1);

// Test-only real LOGIN/process. Its connection credentials remain in memory/environment, never evidence.
$input = json_decode((string) getenv('EDUFY_AUTHORITY_WORKER'), true, flags: JSON_THROW_ON_ERROR);
$pdo = null;
try {
    if (($input['mode'] ?? 'sql') === 'transfer') {
        require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
        $app = require getenv('EDUFY_TEST_APP').'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config()->set('database.connections.pgsql', $input['connection']);
        Illuminate\Support\Facades\DB::purge('pgsql');
        $pdo = Illuminate\Support\Facades\DB::connection()->getPdo();
    } else {
        $c = $input['connection'];
        $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    $pdo->exec("SET search_path = government; SET statement_timeout = '30s'; SET lock_timeout = '25s'");
    $pdo->prepare("SELECT set_config('application_name', ?, false)")->execute(['authority-'.$input['slot']]);
    if (($input['mode'] ?? 'sql') === 'transfer') {
        Illuminate\Support\Facades\DB::beginTransaction();
        app(Edufy\Kernel\Tenancy\TenantContext::class)->runFor(new Edufy\Kernel\Tenancy\TenantKey('school', $input['school']),
            fn () => app(Government\Domain\Ministry\Services\SchoolJurisdictionService::class)->transfer(
                $input['school'], $input['ministry'], $input['actor'], $input['from']));
    } else {
        $pdo->beginTransaction();
        $pdo->prepare($input['sql'])->execute($input['bindings']);
    }
    touch($input['barrier'].'/'.$input['slot'].'.mutated');
    $deadline = microtime(true) + 25;
    while (($input['hold'] ?? false) && ! is_file($input['barrier'].'/'.$input['slot'].'.release')) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Authority worker release barrier timed out');
        }
        usleep(10000);
    }
    if (($input['mode'] ?? 'sql') === 'transfer') {
        Illuminate\Support\Facades\DB::commit();
    } else {
        $pdo->commit();
    }
    echo json_encode($pdo->query('SELECT session_user AS login, epoch::text, cursor::text FROM government.gov_jurisdiction_authority_epoch')->fetch(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if ($pdo?->inTransaction()) {
        $pdo->rollBack();
    }
    // No SQL, bindings, configuration or credential is printed on a failed test worker.
    fwrite(STDERR, get_class($error).': jurisdiction authority worker failed ('.$error->getCode().')');
    exit(1);
}
