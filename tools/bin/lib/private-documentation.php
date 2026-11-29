<?php

declare(strict_types=1);

namespace EdufyTools;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** Establish the precise set of HTTP-served files from a completed VitePress distribution. */
function privateDocumentationManifest(string $site, string $mimeFile, bool $checkImmutable = false): array
{
    if (realpath($site) !== $site || ! is_dir($site)) {
        throw new RuntimeException('Private documentation site is missing or symlinked.');
    }
    $mimeTypes = json_decode(file_get_contents($mimeFile), true, flags: JSON_THROW_ON_ERROR);
    $manifest = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($files as $file) {
        $path = substr($file->getPathname(), strlen($site) + 1);
        if ($file->isLink() || ! preg_match('~\A(?:[A-Za-z0-9@_][A-Za-z0-9@_.-]*/)*[A-Za-z0-9@_][A-Za-z0-9@_.-]*\z~D', $path)) {
            throw new RuntimeException('Unsafe documentation path: '.$path);
        }
        if ($checkImmutable && ($file->getOwner() !== 0 || ($file->getPerms() & 0222) !== 0)) {
            throw new RuntimeException('Mutable documentation entry: '.$path);
        }
        if ($file->isDir()) {
            continue;
        }
        $ext = $file->getExtension();
        $mime = $mimeTypes['.'.$ext] ?? null;
        if (! $file->isFile() || $mime === null) {
            throw new RuntimeException('Unsupported documentation file: '.$path);
        }
        $bytes = file_get_contents($file->getPathname());
        if ($bytes === false) {
            throw new RuntimeException('Cannot read documentation file: '.$path);
        }
        $remoteResource = match ($ext) {
            'html' => '~<(?:script|link)\b[^>]*(?:src|href)\s*=\s*["\x27](?:https?:)?//~i',
            'css' => '~(?:@import\s+(?:url\()?|url\()\s*["\x27]?(?:https?:)?//~i',
            'js', 'mjs' => '~\bimport\s*(?:\(\s*|[^;\n]*?\bfrom\s*)?["\x27](?:https?:)?//~i',
            default => null,
        };
        if (($remoteResource && preg_match($remoteResource, $bytes)) ||
            (in_array($ext, ['css', 'js', 'mjs'], true) && preg_match('~(?:/\*|//)[#@]\s*sourceMappingURL=~', $bytes))) {
            throw new RuntimeException('Remote dependency or source map in documentation file: '.$path);
        }
        $manifest[$path] = ['mime' => $mime, 'sha256' => hash('sha256', $bytes)];
    }
    $index = (string) @file_get_contents($site.'/index.html');
    if (! isset($manifest['index.html'], $manifest['hashmap.json']) || ! str_contains($index, 'href="/documentation/logout"')
        || ! str_contains($index, 'src="/documentation/assets/')) {
        throw new RuntimeException('Expected a VitePress site built for private /documentation/.');
    }
    ksort($manifest, SORT_STRING);

    return $manifest;
}

function inspectPrivateDocumentation(string $service): int
{
    $app = '/var/www/html';
    $root = $app.'/var/private-documentation';
    foreach ([$app.'/public/documentation', $app.'/public/private-documentation', $app.'/storage/private-documentation'] as $path) {
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException('Unexpected documentation in '.$path);
        }
    }
    if ($service !== 'identity') {
        if (file_exists($root) || is_link($root)) {
            throw new RuntimeException('Private documentation belongs only to Identity.');
        }

        return 0;
    }
    foreach ([$root, $root.'/site', $root.'/manifest.json'] as $path) {
        if (realpath($path) !== $path || fileowner($path) !== 0 || (fileperms($path) & 0222) !== 0) {
            throw new RuntimeException('Missing, symlinked or mutable documentation: '.$path);
        }
    }
    $manifest = privateDocumentationManifest($root.'/site', $app.'/vendor/edufy/identity/resources/documentation-mime.json', true);
    $expected = json_decode(file_get_contents($root.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    if ($manifest !== $expected) {
        throw new RuntimeException('Private documentation manifest differs from the site files.');
    }

    return count($manifest);
}
