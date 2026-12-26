<?php

declare(strict_types=1);

namespace EdufyTools\Manifest;

use Edufy\Runtime\Operations\ManifestCompiler;
use Edufy\Sdk\ModuleManifest;

/**
 * Discovers module manifests across module `src/` roots and compiles them via ManifestCompiler.
 */
final class SdkManifestBridge
{
    /** @return list<string> */
    #[\NoDiscard]
    public function discoverManifestFiles(string $root, ?string $serviceFilter = null): array
    {
        $pattern = $serviceFilter !== null
            ? $root.'/modules/'.$serviceFilter.'/*/src/*ModuleManifest.php'
            : $root.'/modules/*/*/src/*ModuleManifest.php';

        $files = glob($pattern) ?: [];
        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * @param  list<ModuleManifest>  $manifests
     * @return array{schema_version: int, manifest_hash: string, modules: list<array<string, mixed>>, operations: list<array<string, mixed>>}
     */
    #[\NoDiscard]
    public function compileManifests(array $manifests): array
    {
        return (new ManifestCompiler)->compile($manifests);
    }
}
