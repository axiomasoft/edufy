#!/usr/bin/env bash
set -euo pipefail

php -r '
$composer = json_decode(file_get_contents("composer.json"), true, flags: JSON_THROW_ON_ERROR);
$prefixes = array_keys(array_filter($composer["autoload"]["psr-4"], fn (string $path): bool => str_starts_with($path, "Modules/")));
$installed = json_decode(file_get_contents("vendor/composer/installed.json"), true, flags: JSON_THROW_ON_ERROR);
$packages = $installed["packages"] ?? $installed;
foreach ($prefixes as $prefix) {
    foreach ($packages as $package) {
        foreach (($package["autoload"]["psr-4"] ?? []) as $vendorPrefix => $_) {
            if ($vendorPrefix === $prefix) {
                fwrite(STDERR, "PSR-4 prefix collision: {$prefix} is also provided by {$package["name"]}\n");
                exit(1);
            }
        }
    }
}
echo "PSR-4 module prefixes are unique.\n";
'
