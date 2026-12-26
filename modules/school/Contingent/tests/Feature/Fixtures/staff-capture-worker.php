<?php

declare(strict_types=1);
use Contingent\Contracts\VettingProcess;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StaffVerification;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;

// Synthetic run-owned input; credentials stay in the child environment, never in evidence.
$input = json_decode((string) getenv('EDUFY_STAFF_CAPTURE_WORKER'), true, flags: JSON_THROW_ON_ERROR);
$pdo = null;
try {
    $c = $input['connection'];
    if ($input['mode'] === 'pdo') {
        $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } else {
        require dirname(__DIR__, 4).'/SchoolOrg/tests/Support/worker-bootstrap.php';
        config()->set('database.connections.pgsql', $c);
        DB::purge('pgsql');
        $pdo = DB::connection()->getPdo();
    }
    $pdo->exec("SET search_path=school; SET statement_timeout='25s'; SET lock_timeout='20s'; SET application_name='staff-capture-worker'");
    if ($input['mode'] === 'pdo') {
        $pdo->beginTransaction();
        $pdo->prepare($input['sql'])->execute($input['bindings']);
        $pdo->commit();
    } else {
        app(TenantContext::class)->runFor(new TenantKey('school', $input['school']),
            fn () => $input['kind'] === 'fsm'
                ? app(VettingProcess::class)->fire('vetting.withdraw', $input['row'], [], $input['actor'])
                : DB::transaction(function () use ($input): void {
                    if (in_array($input['kind'], ['projection', 'user'], true)) {
                        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?,0))', [$input['key']]);
                    } else {
                        $model = $input['kind'] === 'staff' ? SchoolStaff::class : StaffVerification::class;
                        $model::query()->whereKey($input['row'])->lockForUpdate()->firstOrFail();
                    }
                }));
    }
    echo json_encode($pdo->query('SELECT session_user AS login,epoch::text,cursor::text FROM school.org_school_capture_epoch')->fetch(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if ($pdo?->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, get_class($error).': staff capture worker failed ('.$error->getCode().')');
    exit(1);
}
