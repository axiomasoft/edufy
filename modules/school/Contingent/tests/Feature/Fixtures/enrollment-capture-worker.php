<?php

declare(strict_types=1);

// Synthetic run-owned input. Runtime credentials stay in the child environment, never in evidence.
$input = json_decode((string) getenv('EDUFY_ENROLLMENT_CAPTURE_WORKER'), true, flags: JSON_THROW_ON_ERROR);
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
    $pdo->exec("SET search_path = school; SET statement_timeout = '25s'; SET lock_timeout = '20s'");
    $pdo->exec("SET application_name = 'enrollment-capture-worker'");
    if ($input['mode'] === 'pdo') {
        $pdo->beginTransaction();
        $pdo->prepare($input['sql'])->execute($input['bindings']);
        $pdo->commit();
    } elseif ($input['mode'] === 'prelock') {
        app(\Edufy\Kernel\Tenancy\TenantContext::class)->runFor(new \Edufy\Kernel\Tenancy\TenantKey('school', $input['school']),
            fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($input): void {
                if ($input['grain'] === 'pair') {
                    \Illuminate\Support\Facades\DB::select($input['sql'], $input['bindings']);
                } else {
                    // Exercise the same tenant-scoped ORM prelock as the real writer/FSM.
                    // Arbitrary raw source reads retain their independent tenant-SQL restrictions.
                    $model = $input['grain'] === 'school' ? \Contingent\Domain\Models\SchoolEnrollment::class : \Contingent\Domain\Models\StudentEnrollment::class;
                    $model::query()->whereKey($input['bindings'][0])->lockForUpdate()->firstOrFail();
                }
            }));
    } else {
        \SchoolOrg\Tests\Support\SchoolPolicy::forEverySchool();
        app(\Edufy\Kernel\Tenancy\TenantContext::class)->runFor(new \Edufy\Kernel\Tenancy\TenantKey('school', $input['school']),
            fn () => app(\Contingent\Contracts\EducationFormProcess::class)->fire('form.change', $input['enrollment'], ['education_form' => 'distance'], $input['actor']));
    }
    echo json_encode($pdo->query('SELECT session_user AS login,epoch::text,cursor::text FROM school.org_school_capture_epoch')->fetch(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if ($pdo?->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, get_class($error).': enrollment capture worker failed ('.$error->getCode().')');
    exit(1);
}
