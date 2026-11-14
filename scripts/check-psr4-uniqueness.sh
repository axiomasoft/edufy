#!/usr/bin/env bash
# PSR-4 prefix uniqueness across the workspace: every prefix declared by a module
# (modules/<service>/<Module>/composer.json) or chassis package (packages/*/composer.json),
# autoload and autoload-dev, is declared exactly once and by no third-party vendor package.
set -euo pipefail

# Globs are repository-root relative and must not follow the caller's cwd.
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

php -r '
$owners = [];
$problems = [];
foreach (array_merge(glob("modules/*/*/composer.json") ?: [], glob("packages/*/composer.json") ?: []) as $file) {
    $composer = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    foreach (["autoload", "autoload-dev"] as $section) {
        foreach (($composer[$section]["psr-4"] ?? []) as $prefix => $_) {
            if (isset($owners[$prefix])) {
                $problems[] = "PSR-4 prefix collision: {$prefix} in {$owners[$prefix]} and {$file}";
            }
            $owners[$prefix] = $file;
        }
    }
}
if ($owners === []) {
    fwrite(STDERR, "No module/package composer.json found.\n");
    exit(1);
}
$ownNames = [];
foreach (array_unique(array_values($owners)) as $file) {
    $ownNames[] = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)["name"] ?? "";
}
if (is_file("vendor/composer/installed.json")) {
    $installed = json_decode(file_get_contents("vendor/composer/installed.json"), true, flags: JSON_THROW_ON_ERROR);
    foreach (($installed["packages"] ?? $installed) as $package) {
        if (in_array($package["name"], $ownNames, true)) {
            continue;
        }
        foreach (array_merge($package["autoload"]["psr-4"] ?? [], $package["autoload-dev"]["psr-4"] ?? []) as $prefix => $_) {
            if (isset($owners[$prefix])) {
                $problems[] = "PSR-4 prefix collision: {$prefix} ({$owners[$prefix]}) is also provided by {$package["name"]}";
            }
        }
    }
}
if ($problems !== []) {
    fwrite(STDERR, implode("\n", $problems)."\n");
    exit(1);
}
echo "PSR-4 prefixes are unique (".count($owners)." prefixes).\n";
'
