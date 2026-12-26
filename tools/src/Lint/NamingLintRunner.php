<?php

declare(strict_types=1);

namespace EdufyTools\Lint;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * 7 bijective architectural naming & layout rules aligned with FlexCRM's NamingLintRunner.
 */
final class NamingLintRunner
{
    /** @var list<string> */
    public const array ALLOWED_MODULE_SRC_DIRS = [
        'Domain',
        'Application',
        'Infrastructure',
        'Presentation',
        'Contracts',
    ];

    /** @return list<array{rule: string, path: string, message: string}> */
    #[\NoDiscard]
    public function run(string $root): array
    {
        $violations = [];

        // Rule N1 & N2: 2-level module layout + allowed src/ root dirs & files
        foreach (glob($root.'/modules/*/*', GLOB_ONLYDIR) ?: [] as $moduleDir) {
            $relModule = substr($moduleDir, strlen($root) + 1);
            $moduleName = basename($moduleDir);
            $composerPath = $moduleDir.'/composer.json';
            if (! is_file($composerPath)) {
                $violations[] = ['rule' => 'N1_module_composer', 'path' => $relModule, 'message' => 'Missing composer.json'];

                continue;
            }
            $composer = json_decode((string) file_get_contents($composerPath), true);
            $pkgName = is_array($composer) && is_string($composer['name'] ?? null) ? $composer['name'] : '';
            // Rule N3: Composer package name prefix
            if (! preg_match('/^edufy\/[a-z][a-z0-9-]*$/D', $pkgName)) {
                $violations[] = ['rule' => 'N3_composer_name', 'path' => $relModule.'/composer.json', 'message' => "Invalid package name '{$pkgName}'"];
            }
            // Rule N4: src/ contains strictly the 5 Clean Architecture layer dirs + <Module>ServiceProvider.php + optional <Module>ModuleManifest.php
            $srcDir = $moduleDir.'/src';
            if (is_dir($srcDir)) {
                foreach (scandir($srcDir) ?: [] as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $full = $srcDir.'/'.$entry;
                    if (is_dir($full) && ! in_array($entry, self::ALLOWED_MODULE_SRC_DIRS, true)) {
                        $violations[] = [
                            'rule' => 'N4_stray_src_dir',
                            'path' => $relModule.'/src/'.$entry,
                            'message' => "Top-level module src/ directory '{$entry}' is outside the 5 Clean Architecture layers.",
                        ];
                    } elseif (is_file($full)) {
                        $allowedFiles = [
                            $moduleName.'ServiceProvider.php',
                            $moduleName.'ModuleManifest.php',
                        ];
                        if (! in_array($entry, $allowedFiles, true)) {
                            $violations[] = [
                                'rule' => 'N4_stray_src_file',
                                'path' => $relModule.'/src/'.$entry,
                                'message' => "Top-level module src/ file '{$entry}' is not {$moduleName}ServiceProvider.php or {$moduleName}ModuleManifest.php.",
                            ];
                        }
                    }
                }
            }
        }

        // Rule N5: Forbidden session advisory locks / zero-seed hashtextextended (excluding legacy allowlist)
        $lockManifest = $root.'/architecture/manifests/advisory-lock-seeds.json';
        $legacyAllow = [];
        if (is_file($lockManifest)) {
            $lm = json_decode((string) file_get_contents($lockManifest), true);
            $debt = is_array($lm) && is_array($lm['legacy_debt'] ?? null) ? $lm['legacy_debt'] : [];
            foreach ($debt as $item) {
                if (is_array($item) && is_string($item['path'] ?? null)) {
                    $legacyAllow[$item['path']] = true;
                }
            }
        }

        // Rule N6: No banned legacy PG GUC names in packages/
        $packagesDir = $root.'/packages';
        if (is_dir($packagesDir)) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($packagesDir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $rel = substr($file->getPathname(), strlen($root) + 1);
                if (str_contains($rel, '/tests/') || str_contains($rel, '/tests-pgsql/') || str_contains($rel, '/vendor/')) {
                    continue;
                }
                $code = (string) file_get_contents($file->getPathname());
                if (preg_match('/\bpg_(?:try_)?advisory_(?:lock|unlock)\s*\(/i', $code) === 1 && ! isset($legacyAllow[$rel])) {
                    $violations[] = ['rule' => 'N5_session_advisory_lock', 'path' => $rel, 'message' => 'Session-level advisory lock forbidden in chassis (S09).'];
                }
                if (preg_match('/current_setting\s*\(\s*\'(?:app\.current_tenant|flexcrm\.)/i', $code) === 1) {
                    $violations[] = ['rule' => 'N6_banned_pg_guc', 'path' => $rel, 'message' => 'Banned/foreign PostgreSQL GUC literal detected.'];
                }
            }
        }

        // Rule N7: Every module owns tests/owner-boundaries.json
        foreach (glob($root.'/modules/*/*', GLOB_ONLYDIR) ?: [] as $moduleDir) {
            $relModule = substr($moduleDir, strlen($root) + 1);
            if (! is_file($moduleDir.'/tests/owner-boundaries.json')) {
                $violations[] = ['rule' => 'N7_owner_boundaries', 'path' => $relModule.'/tests/owner-boundaries.json', 'message' => 'Missing tests/owner-boundaries.json'];
            }
        }

        return $violations;
    }
}
