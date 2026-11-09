<?php

declare(strict_types=1);

// Run-owned runtime credentials stay in the child environment, never retained evidence.
$input = json_decode((string) getenv('EDUFY_JOURNAL_CAPTURE_WORKER'), true, flags: JSON_THROW_ON_ERROR);
$pdo = null;
try {
    $c = $input['connection'];
    if ($input['mode'] === 'pdo') {
        $pdo = new PDO("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } else {
        require dirname(__DIR__, 4).'/SchoolOrg/tests/Support/worker-bootstrap.php';
        config()->set('database.connections.pgsql', $c);
        \Illuminate\Support\Facades\DB::purge('pgsql');
        $pdo = \Illuminate\Support\Facades\DB::connection()->getPdo();
    }
    $pdo->exec("SET search_path=school; SET statement_timeout='25s'; SET lock_timeout='20s'; SET application_name='journal-capture-worker'");
    if ($input['mode'] === 'pdo') {
        $pdo->beginTransaction();
        $pdo->prepare($input['sql'])->execute($input['bindings']);
        $pdo->commit();
    } else {
        app(\Edufy\Kernel\Tenancy\TenantContext::class)->runFor(new \Edufy\Kernel\Tenancy\TenantKey('school', $input['school']),
            fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($input): void {
                if (str_contains($input['sql'], 'pg_advisory_xact_lock')) {
                    \Illuminate\Support\Facades\DB::select($input['sql'], $input['bindings']);
                    return;
                }
                preg_match('/FROM school\.([a-z_]+)/', $input['sql'], $match);
                $model = match ($match[1] ?? null) {
                    'jrn_marks' => \Journal\Domain\Models\Mark::class,
                    'jrn_attendance' => \Journal\Domain\Models\Attendance::class,
                    'jrn_gia_admissions' => \Journal\Domain\Models\GiaAdmission::class,
                    'jrn_gia_results' => \Journal\Domain\Models\GiaResult::class,
                    'jrn_submissions' => \Journal\Domain\Models\Submission::class,
                    'lsn_assignments' => \Journal\Domain\Models\Assignment::class,
                    'jrn_finalized_statements' => \Journal\Domain\Models\FinalizedStatement::class,
                };
                $query = $model::query();
                str_ends_with($input['sql'], 'SHARE') ? $query->sharedLock()->firstOrFail() : $query->lockForUpdate()->firstOrFail();
            }));
    }
    echo json_encode($pdo->query('SELECT session_user AS login,epoch::text,cursor::text FROM school.org_school_capture_epoch')->fetch(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if ($pdo?->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, get_class($error).': Journal capture worker failed ('.$error->getCode().')'.($error instanceof LogicException ? ': '.$error->getMessage() : ''));
    exit(1);
}
