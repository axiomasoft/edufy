<?php

declare(strict_types=1);
use App\Runtime\CacheIdentity;

$source = dirname(__DIR__, 4);
require_once $source.'/bootstrap/runtime.php';
require_once $source.'/app/Runtime/CacheIdentity.php';
$root = $source.'/storage/hybrid/a2-tooling/concurrent-cache-'.bin2hex(random_bytes(5));
$selection = ['base_path' => $source, 'cache_root' => $root.'/bootstrap', 'runtime' => 'admin', 'process' => 'console',
    'revision' => str_repeat('a', 40), 'composition_sha256' => str_repeat('b', 64), 'artifact_sha256' => str_repeat('c', 64), 'context' => 'test'];
$script = 'require $argv[1]."/bootstrap/runtime.php"; require $argv[1]."/app/Runtime/CacheIdentity.php"; '
    .'$cache=new App\\Runtime\\CacheIdentity(json_decode($argv[2],true)); '
    .'for($i=0;$i<50;$i++){ $cache->write($i%2?"packages":"services", "<?php return ".var_export(str_repeat("x",50000).$argv[3].$i,true).";");$cache->verify(); } echo "ok\\n";';
$children = [];
for ($index = 0; $index < 4; $index++) {
    $pipes = [];
    $child = proc_open([PHP_BINARY, '-r', $script, $source, json_encode($selection, JSON_THROW_ON_ERROR), (string) $index], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($child)) {
        throw new RuntimeException('Cannot start concurrent cache fixture');
    }
    $children[] = [$child, $pipes];
}
foreach ($children as [$child,$pipes]) {
    $out = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($child) !== 0 || $error !== '' || $out !== "ok\n") {
        throw new RuntimeException('Concurrent cache generation failed: '.$out.$error);
    }
}
(new CacheIdentity($selection))->verify();
echo json_encode(['parallel_writers' => 4, 'writes_and_verifications' => 200, 'database' => 'not_loaded', 'retained_fixture' => $root], JSON_THROW_ON_ERROR)."\n";
