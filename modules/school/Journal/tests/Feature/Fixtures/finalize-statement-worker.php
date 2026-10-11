<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Journal\Application\Finalization\FinalizeTerm;
use Tests\Support\TestResourceGuard;

$root = dirname(__DIR__, 6);
require $root.'/tests/bootstrap.php';
/** @var Application $app */
$app = require $root.'/bootstrap/app.php';
app(Kernel::class)->bootstrap();
TestResourceGuard::assertSafe($app);
CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-09-14 10:00:00', 'UTC'));
/** @var list<string> $argv */
/** @var array{school_id:string,term_id:string,actor_id:string,composition:non-empty-list<array{student_id:string,class_subject_id:string}>} $input */
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
DB::statement("SET lock_timeout = '15s'");
DB::select("SELECT set_config('application_name', ?, false)", [$argv[2]]);
$statement = app(TenantContext::class)->runFor(new TenantKey('school', $input['school_id']), fn () => app(FinalizeTerm::class)->finalizeStatement(composition: $input['composition'], termId: $input['term_id'], actorId: $input['actor_id'], idempotencyKey: 'concurrent-statement', confirmed: true));
/** @var object{pid:int} $backend */
$backend = DB::selectOne('SELECT pg_backend_pid() AS pid');
echo json_encode(['id' => $statement->id, 'pid' => $backend->pid], JSON_THROW_ON_ERROR);
