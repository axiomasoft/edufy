<?php

declare(strict_types=1);

namespace Identity\Presentation\Http;

use Illuminate\Http\Response;

final readonly class PrivateDocumentation
{
    public function __construct(private string $root) {}

    public function read(string $path): Response
    {
        $root = realpath($this->root);
        $manifestPath = $root === false ? false : realpath($root.'/manifest.json');
        $site = $root === false ? false : realpath($root.'/site');
        if ($root !== $this->root || $manifestPath !== $root.'/manifest.json' || $site !== $root.'/site' || ! is_dir($site)) {
            return response('Documentation unavailable.', 404);
        }
        $manifest = json_decode((string) @file_get_contents($manifestPath), true);
        $types = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/documentation-mime.json'), true);
        $file = match (true) {
            $path === '' => 'index.html',
            str_ends_with($path, '/') => $path.'index.html',
            pathinfo($path, PATHINFO_EXTENSION) !== '' => $path,
            isset($manifest[$path.'/index.html']) => $path.'/index.html',
            default => $path.'.html',
        };
        $entry = is_array($manifest) ? ($manifest[$file] ?? null) : null;
        $mime = $types['.'.pathinfo($file, PATHINFO_EXTENSION)] ?? null;
        if (! self::safePath($file) || ! is_string($mime) || ($entry['mime'] ?? null) !== $mime
            || ! is_string($entry['sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $entry['sha256']) !== 1) {
            return response('Page not found.', 404);
        }
        $target = $site.'/'.$file;
        if (realpath($target) !== $target || ! is_file($target)) {
            return response('Page not found.', 404);
        }
        $contents = @file_get_contents($target);
        if ($contents === false || ! hash_equals($entry['sha256'], hash('sha256', $contents))) {
            return response('Page not found.', 404);
        }

        $headers = ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin', 'Referrer-Policy' => 'no-referrer'];
        if (str_starts_with($mime, 'text/html;')) {
            $headers['Content-Security-Policy'] = "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action 'none'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:";
        }

        return response($contents, 200, $headers);
    }

    /** VitePress emits ASCII segments, including @ in local-search chunk names. */
    public static function safePath(string $path): bool
    {
        return preg_match('~\A[A-Za-z0-9_@-][A-Za-z0-9_@.\-]*(?:/[A-Za-z0-9_@-][A-Za-z0-9_@.\-]*)*\z~', $path) === 1;
    }
}
