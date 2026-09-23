<?php

declare(strict_types=1);
use Illuminate\Filesystem\Filesystem;
use Platform\Application\Scaffold\ScaffoldModule;

/**
 * Isolated worker: scaffold one module into a fixture tree. Used by the concurrent lock test.
 */
$projectRoot = $argv[1] ?? '';
$name = $argv[2] ?? '';
$autoload = $argv[3] ?? '';

if ($projectRoot === '' || $name === '' || $autoload === '') {
    fwrite(STDERR, "usage: scaffold-worker.php <projectRoot> <Name> <autoload>\n");
    exit(2);
}

require $autoload;

$scaffolder = new ScaffoldModule(new Filesystem);
$scaffolder->handle(name: $name, projectRoot: $projectRoot, registerHostBootstrap: true);
