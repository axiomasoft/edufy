<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceWorker;
use Identity\Application\Users\MergeDuplicateAccounts;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

$appRoot = getenv('EDUFY_TEST_APP');
if (! is_string($appRoot) || $appRoot === '') {
    fwrite(STDERR, "EDUFY_TEST_APP is required\n");
    exit(1);
}
require $appRoot.'/vendor/autoload.php';
$app = ServiceWorker::boot();

/** @var list<string> $argv */
/** @var array{mode:string,source:string,target:string,actor:string,name:string} $input */
$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
DB::statement("SET lock_timeout = '15s'");
DB::select('SELECT set_config(\'application_name\', ?, false)', [$input['name']]);
try {
    if ($input['mode'] === 'merge') {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(MergeDuplicateAccounts::class)->merge($input['actor'], $input['source'], $input['target'], $input['source'].':'.$input['target'], 'concurrent confirmed duplicate'));
    } else {
        DB::connection()->getPdo()->prepare('INSERT INTO sessions (id, user_id, payload, last_activity) VALUES (?, ?, ?, ?)')->execute([$input['name'], $input['source'], '', 1]);
    }
    $status = 'ok';
} catch (DomainException|AuthorizationException) {
    $status = 'denied';
} catch (PDOException $e) {
    if (! str_contains($e->getMessage(), 'account alias forbidden')) {
        throw $e;
    }
    $status = 'denied';
}
echo json_encode(['status' => $status], JSON_THROW_ON_ERROR);
