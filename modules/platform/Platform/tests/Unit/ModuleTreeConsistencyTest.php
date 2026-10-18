<?php

declare(strict_types=1);

use Illuminate\Filesystem\Filesystem;
use Platform\Application\Registry\ModuleTreeConsistency;

it('detects an extra module directory that is absent from the registry fixture', function (): void {
    $root = storage_path('framework/testing/policy-snapshot-tree-'.bin2hex(random_bytes(4)));
    mkdir($root.'/GhostMod', recursive: true);
    mkdir($root.'/Platform', recursive: true);

    $extras = ModuleTreeConsistency::unregisteredDirectories(
        modulesRoot: $root,
        registryNames: ['Platform'],
    );

    expect($extras)->toBe(['GhostMod']);
    (new Filesystem)->deleteDirectory($root);
});
