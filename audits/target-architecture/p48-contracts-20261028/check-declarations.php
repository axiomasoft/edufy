<?php

declare(strict_types=1);

// Receipt-specific, read-only checks. No application boot, database, providers or full contract gate.
use function EdufyTools\moduleClassFile;
use function EdufyTools\portInterfaceMethods;

$root = dirname(__DIR__, 3);
require $root.'/tools/bin/lib/unavailable-capabilities.php';
$read = static fn (string $path): array => json_decode((string) file_get_contents($root.'/'.$path), true, flags: JSON_THROW_ON_ERROR);
$prior = static fn (string $path): array => json_decode((string) shell_exec('git -C '.escapeshellarg($root).' show '.escapeshellarg('dc1c1427d95621b0d96927af7a8226efd2912c09:'.$path)), true, flags: JSON_THROW_ON_ERROR);
$check = static function (bool $ok, string $label): void {
    if (! $ok) {
        throw new RuntimeException($label);
    }
    echo 'PASS '.$label.PHP_EOL;
};

$moderation = $read('contracts/moderation/http/v1/operations.json');
$operations = array_column($moderation['operations'], null, 'id');
$manifest = $read('apps/moderation/service.json');
$http = array_keys($operations);
sort($http, SORT_STRING);
$events = array_values(array_unique(array_map(
    static fn (string $path): string => basename(dirname($path)),
    glob($root.'/contracts/moderation/events/*/v*.schema.json') ?: [],
)));
sort($events, SORT_STRING);
$check($manifest['provides']['http'] === $http, 'moderation provides.http equals sorted owner operations');
$check($manifest['provides']['events'] === $events, 'moderation provides.events equals sorted unique owner event names');
$oldManifest = $prior('apps/moderation/service.json');
$check($oldManifest['provides']['http'] !== $http && $oldManifest['provides']['events'] !== $events,
    'negative receipt examples: original moderation declarations fail both equality checks');

foreach (['community', 'school'] as $service) {
    $path = 'apps/'.$service.'/service.json';
    $check(in_array('moderation.case_status.read', $read($path)['consumes']['http'], true), $service.' declares the existing case-status client call');
    $check(! in_array('moderation.case_status.read', $prior($path)['consumes']['http'], true), 'negative receipt example: original '.$service.' manifest omits case-status');
}

$schoolPath = 'contracts/school/http/v1/operations.json';
$school = array_column($read($schoolPath)['operations'], null, 'id');
$ports = $operations['moderation.case_status.read']['ports'];
foreach (['moderation.sanctions.check', 'moderation.prescreen.request'] as $id) {
    foreach ($operations[$id]['ports'] as $port) {
        if ($port['consumer_module'] === 'Marketplace') {
            $ports[] = $port;
        }
    }
}
$marketplacePrescreen = array_values(array_filter($operations['moderation.prescreen.request']['ports'],
    static fn (array $port): bool => $port['consumer_module'] === 'Marketplace'));
$check(count($marketplacePrescreen) === 1, 'Marketplace prescreen is declared once under the moderation owner');
$check(array_column($school['school.prescreen_port.start']['ports'], 'consumer_module') === ['ContentStudio'],
    'legacy school prescreen keeps the ContentStudio port and drops the removed Marketplace port');
$ports = array_merge($ports, $school['school.prescreen_port.start']['ports']);
foreach ($ports as $port) {
    $dir = $root.'/modules/'.$port['consumer_service'].'/'.$port['consumer_module'];
    $composer = json_decode((string) file_get_contents($dir.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $psr4 = $composer['autoload']['psr-4'];
    $file = moduleClassFile($dir, $psr4, $port['port']);
    $check($file !== null && in_array($port['method'], portInterfaceMethods($file, $port['port']) ?? [], true),
        $port['port'].'::'.$port['method'].' resolves through production PSR-4');
    $adapter = $port['adapter'] ?? $port['unavailable_adapter'];
    $check(moduleClassFile($dir, $psr4, $adapter) !== null, $adapter.' resolves through production PSR-4');
}
$oldSchool = array_column($prior($schoolPath)['operations'], null, 'id');
$oldPort = $oldSchool['school.prescreen_port.start']['ports'][0];
$dir = $root.'/modules/commerce/Marketplace';
$psr4 = $read('modules/commerce/Marketplace/composer.json')['autoload']['psr-4'];
$check(moduleClassFile($dir, $psr4, $oldPort['port']) === null
    && moduleClassFile($dir, $psr4, $oldPort['unavailable_adapter']) === null,
    'negative receipt examples: original Marketplace school port and unavailable adapter do not resolve');

foreach (['moderation', 'school'] as $owner) {
    $path = 'contracts/'.$owner.'/http/v1/operations.json';
    $current = $read($path);
    $baseline = $prior($path);
    foreach (['current', 'baseline'] as $which) {
        foreach (${$which}['operations'] as &$operation) {
            unset($operation['ports']);
        }
        unset($operation);
    }
    $check($current === $baseline, $owner.' wire operations, examples and schema references unchanged');

    $path = 'contracts/'.$owner.'/http/v1/openapi.generated.json';
    $document = $read($path);
    foreach ($read('contracts/'.$owner.'/http/v1/operations.json')['operations'] as $operation) {
        $consumers = array_values(array_unique(array_map(
            static fn (array $port): string => $port['consumer_service'].'/'.$port['consumer_module'],
            $operation['ports'] ?? [],
        )));
        sort($consumers, SORT_STRING);
        if ($document['paths'][$operation['path']]['post']['x-edufy-consumers'] !== $consumers) {
            throw new RuntimeException($operation['id'].' OpenAPI consumer drift');
        }
    }
    $check(true, $owner.' OpenAPI consumer metadata matches owner ports');
    $baseline = $prior($path);
    foreach (['document', 'baseline'] as $which) {
        foreach (${$which}['paths'] as &$route) {
            unset($route['post']['x-edufy-consumers']);
        }
        unset($route);
    }
    $check($document === $baseline, $owner.' OpenAPI wire surface unchanged');
}

$commerce = $read('apps/commerce/service.json')['consumes']['http'];
foreach (['moderation.case_status.read', 'moderation.prescreen.request', 'moderation.sanctions.check'] as $id) {
    echo (in_array($id, $commerce, true) ? 'RESOLVED ' : 'PENDING ').'apps/commerce/service.json consumes.http: '.$id.PHP_EOL;
}
echo 'Scoped declaration checks complete; acceptance and P4.8 review remain with the coordinator.'.PHP_EOL;
