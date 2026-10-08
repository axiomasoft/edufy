<?php

declare(strict_types=1);

use Contingent\Contracts\EnrollmentException;
use Contingent\Contracts\EnrollmentService;
use Identity\Contracts\SchoolContextResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestResourceGuard;

require_once __DIR__.'/TestResourceGuard.php';

TestResourceGuard::configure();
$expectedDatabase = TestResourceGuard::databaseName();

if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== $expectedDatabase || getenv('FILESYSTEM_DISK') !== 'testing') {
    throw new LogicException('Unsafe enrollment worker process environment');
}
require __DIR__.'/../../vendor/autoload.php';
/** @var Application $app */
$app = require __DIR__.'/../../bootstrap/app.php';
app(Kernel::class)->bootstrap();
TestResourceGuard::assertSafe($app);
/** @var list<string> $argv */
/** @var array{actor:string,school:string,student:string,class:string,order:string,barrier:string} $input */
$input = json_decode(file_get_contents($argv[1]) ?: throw new LogicException('Missing worker fixture.'), true, flags: JSON_THROW_ON_ERROR);
$role = $argv[2];
/** @var object{name:string} $database */
$database = DB::selectOne('select current_database() as name');
if ($app->environment() !== 'testing' || $database->name !== $expectedDatabase || config('filesystems.default') !== 'testing') {
    throw new LogicException('Unsafe enrollment worker environment');
}
DB::select("select set_config('application_name', ?, false)", ['edufy-enroll-p25-'.$role]);
$activate = fn () => app(SchoolContextResolver::class)->runForSchool(userId: $input['actor'], schoolId: $input['school'], operation: fn () => app(EnrollmentService::class)->activate(studentId: $input['student'], schoolId: $input['school'], educationForm: 'full_time', enrolledAt: date('Y-m-d'), actorId: $input['actor'], classId: $input['class'], entryOrderId: $input['order']));
try {
    if ($role === 'a') {
        DB::transaction(function () use ($input, $activate): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['enrollment:'.$input['school'].':'.$input['student']]);
            touch($input['barrier'].'.ready');
            $deadline = microtime(true) + 15;
            while (! is_file($input['barrier'].'.release')) {
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Enrollment release barrier timeout');
                }
                usleep(20000);
            }
            $activate();
        });
    } else {
        $activate();
    }
    echo json_encode(['result' => 'activated'], JSON_THROW_ON_ERROR);
} catch (EnrollmentException $e) {
    echo json_encode(['result' => $e->reason], JSON_THROW_ON_ERROR);
}
