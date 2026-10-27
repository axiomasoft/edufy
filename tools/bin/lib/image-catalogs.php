<?php

declare(strict_types=1);

namespace EdufyTools;

/** Stage foreign release data without copying foreign modules or unrelated HTTP/event contracts. */
function stageOwnerCatalogs(string $root, string $context, string $service): void
{
    $pattern = match ($service) {
        'platform' => 'contracts/*/platform/v1/*.json',
        'notifications' => 'contracts/*/notifications/v1/categories.json',
        default => null,
    };
    if ($pattern === null) {
        return;
    }
    $files = glob($root.'/'.$pattern) ?: [];
    if ($files === []) {
        throw new \RuntimeException('image: release catalogs missing for '.$service);
    }
    foreach ($files as $file) {
        $relative = substr($file, strlen($root) + 1);
        $target = $context.'/'.$relative;
        if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0777, true)) {
            throw new \RuntimeException('image: cannot create catalog directory '.$relative);
        }
        if (! copy($file, $target)) {
            throw new \RuntimeException('image: cannot stage catalog '.$relative);
        }
    }
}
