<?php

declare(strict_types=1);

namespace Platform\Application\Registry;

final class ModuleTreeConsistency
{
    /**
     * Deptrac layers that are not product modules and not `*Contracts`.
     *
     * @var list<string>
     */
    public const SHARED_LAYERS = [
        'SettingsValidationLibraries',
        'AuthorizationPackage',
        'Framework',
        'SchoolTenancy',
        'TransferNotificationPort',
        'CarbonLibraries',
        'ChatomPackage',
        'SymfonyHttpFoundation',
        'PlatformSupport',
        'PlatformSharedDomain',
        'PlatformLifecycle',
        'PlatformStateMachine',
        'SchoolOrgSchoolModel',
    ];

    /**
     * @param  list<string>  $registryNames
     * @return list<string>
     */
    public static function unregisteredDirectories(string $modulesRoot, array $registryNames): array
    {
        if (! is_dir($modulesRoot)) {
            return [];
        }

        $extras = [];

        foreach (scandir($modulesRoot) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || ! is_dir($modulesRoot.'/'.$entry)) {
                continue;
            }

            if (! in_array($entry, $registryNames, true)) {
                $extras[] = $entry;
            }
        }

        sort($extras);

        return $extras;
    }

    /**
     * @param  array<string, string>  $psr4
     * @param  list<string>  $registryNamespaces
     * @return list<string>
     */
    public static function unregisteredModulePsr4(array $psr4, array $registryNamespaces): array
    {
        $extras = [];

        foreach ($psr4 as $namespace => $path) {
            if (preg_match('#^(?:Modules/[^/]+|modules/[^/]+/[^/]+)/src/$#', $path) !== 1) {
                continue;
            }

            if (! in_array($namespace, $registryNamespaces, true)) {
                $extras[] = $namespace;
            }
        }

        sort($extras);

        return $extras;
    }

    /**
     * @param  list<string>  $registryNames
     * @param  list<string>  $sharedLayers
     * @return list<string>
     */
    public static function unregisteredDeptracProductLayers(
        string $deptracYaml,
        array $registryNames,
        array $sharedLayers = self::SHARED_LAYERS,
    ): array {
        $extras = [];

        foreach (self::deptracLayerNames($deptracYaml) as $layer) {
            if (str_ends_with($layer, 'Contracts') || in_array($layer, $sharedLayers, true)) {
                continue;
            }

            if (! in_array($layer, $registryNames, true)) {
                $extras[] = $layer;
            }
        }

        sort($extras);

        return $extras;
    }

    /**
     * @return list<string>
     */
    public static function dependencyOrderViolations(ModuleRegistryReader $registry): array
    {
        $positions = array_flip($registry->moduleNames());
        $violations = [];

        foreach ($registry->modules() as $module) {
            foreach ($module['depends_on'] as $dependency) {
                if (! isset($positions[$dependency])) {
                    $violations[] = "{$module['name']} depends on unknown {$dependency}";

                    continue;
                }

                if ($positions[$dependency] >= $positions[$module['name']]) {
                    $violations[] = "{$module['name']} depends on {$dependency} which is not strictly earlier";
                }
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private static function deptracLayerNames(string $deptracYaml): array
    {
        if (preg_match('/layers:\n(.*)\n  ruleset:/s', $deptracYaml, $matches) !== 1) {
            return [];
        }

        preg_match_all('/name: ([A-Za-z][A-Za-z0-9]*)/', $matches[1], $layerMatches);

        return $layerMatches[1];
    }
}
