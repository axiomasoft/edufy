<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$service = json_decode(file_get_contents($root.'/apps/school/service.json'), true, flags: JSON_THROW_ON_ERROR);
$requires = [];
foreach ($service['modules'] as $module) {
    $manifest = json_decode(file_get_contents($root.'/modules/school/'.$module.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $requires[$manifest['name']] = $manifest['require'];
}

if (isset($requires['edufy/school-org']['edufy/contingent'])) {
    fwrite(STDERR, "SchoolOrg requires Contingent in production.\n");
    exit(1);
}

// Kahn's algorithm: prerequisites precede their consumers.
$pending = [];
$consumers = [];
$ready = new SplQueue;
foreach ($requires as $package => $require) {
    $local = array_intersect_key($require, $requires);
    $pending[$package] = count($local);
    foreach ($local as $dependency => $_constraint) {
        $consumers[$dependency][] = $package;
    }
    if ($local === []) {
        $ready->enqueue($package);
    }
}

$order = [];
while (! $ready->isEmpty()) {
    $package = $ready->dequeue();
    $order[] = $package;
    foreach ($consumers[$package] ?? [] as $consumer) {
        if (--$pending[$consumer] === 0) {
            $ready->enqueue($consumer);
        }
    }
}
if (count($order) !== count($service['modules'])) {
    fwrite(STDERR, 'Unable to order school modules: '.implode(', ', array_keys(array_filter($pending))).PHP_EOL);
    exit(1);
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/modules/school/SchoolOrg/src', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() === 'php' && stripos(file_get_contents($file->getPathname()), 'Contingent\\') !== false) {
        fwrite(STDERR, "Contingent namespace referenced in {$file->getPathname()}\n");
        exit(1);
    }
}
echo 'School module topological order: '.implode(', ', $order).PHP_EOL;
echo "0 Contingent namespace references in SchoolOrg/src.\n";
