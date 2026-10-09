<?php

declare(strict_types=1);

use Identity\Application\Users\MergeDuplicateAccounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Edufy\Kernel\Tenancy\TenantContext;
use Tests\Support\TestResourceGuard;

$root = dirname(__DIR__, 4);
require $root.'/tests/bootstrap.php';
/** @var Application $app */
$app = require $root.'/bootstrap/app.php';
app(Kernel::class)->bootstrap();
TestResourceGuard::assertSafe($app);
/** @var list<string> $argv */
/** @var array{mode:string,source:string,target:string,actor:string,name:string} $input */
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
DB::statement("SET lock_timeout = '15s'");
DB::select("SELECT set_config('application_name', ?, false)", [$input['name']]);
try {
    if ($input['mode'] === 'merge') {
        app(TenantContext::class)->runPlatform(fn () => app(MergeDuplicateAccounts::class)->merge($input['actor'], $input['source'], $input['target'], $input['source'].':'.$input['target'], 'concurrent confirmed duplicate'));
    } else {
        DB::connection()->getPdo()->prepare('INSERT INTO sessions (id, user_id, payload, last_activity) VALUES (?, ?, ?, ?)')->execute([$input['name'], $input['source'], '', 1]);
    }
    $status = 'ok';
} catch (DomainException|AuthorizationException $e) {
    $status = 'denied';
} catch (PDOException $e) {
    if (! str_contains($e->getMessage(), 'account alias forbidden')) {
        throw $e;
    }
    $status = 'denied';
}
echo json_encode(['status' => $status], JSON_THROW_ON_ERROR);
