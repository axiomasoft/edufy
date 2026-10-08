<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TestResourceGuard;

require_once dirname(__DIR__).'/tests/Support/TestResourceGuard.php';
TestResourceGuard::configure();
require dirname(__DIR__).'/vendor/autoload.php';

try {
    $app = require dirname(__DIR__).'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    TestResourceGuard::assertSafe($app);

    $id = TestResourceGuard::runId();
    $mode = $argv[1] ?? '';
    if ($mode === 'write') {
        Storage::disk('testing')->put('isolation/same-name.txt', $id);
        Cache::store('database')->put('isolation-probe', $id, 3600);
        Queue::connection('database')->pushRaw(json_encode(['run_id' => $id], JSON_THROW_ON_ERROR));
    } elseif ($mode !== 'read') {
        throw new RuntimeException('Usage: test-resource-probe.php {write|read}');
    }

    if (Storage::disk('testing')->get('isolation/same-name.txt') !== $id
        || Cache::store('database')->get('isolation-probe') !== $id
        || DB::table('jobs')->where('queue', 'edufy_'.$id)->count() < 1) {
        throw new RuntimeException('Run resources do not contain their own probe values.');
    }

    echo 'TEST_RESOURCE_PROBE_OK '.$id.PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}
