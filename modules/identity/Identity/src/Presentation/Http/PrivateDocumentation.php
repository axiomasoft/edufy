<?php

declare(strict_types=1);

namespace Identity\Presentation\Http;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class PrivateDocumentation
{
    private const array CACHE_HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private string $root,
        private ?bool $accelRedirect = null,
    ) {}

    public function read(string $path): Response
    {
        $root = realpath($this->root);
        $manifestPath = $root === false ? false : realpath($root.'/manifest.json');
        $site = $root === false ? false : realpath($root.'/site');
        if ($root !== $this->root || $manifestPath !== $root.'/manifest.json' || $site !== $root.'/site' || ! is_dir($site)) {
            return response('Documentation unavailable.', 404, self::CACHE_HEADERS);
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
            return response('Page not found.', 404, self::CACHE_HEADERS);
        }
        $target = $site.'/'.$file;
        if (realpath($target) !== $target || ! is_file($target)) {
            return response('Page not found.', 404, self::CACHE_HEADERS);
        }
        $actualHash = @hash_file('sha256', $target);
        if (! is_string($actualHash) || ! hash_equals($entry['sha256'], $actualHash)) {
            return response('Page not found.', 404, self::CACHE_HEADERS);
        }

        $headers = self::CACHE_HEADERS + [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Referrer-Policy' => 'no-referrer',
        ];
        if (str_starts_with($mime, 'text/html;')) {
            $headers['Content-Security-Policy'] = "default-src 'self'; base-uri 'none'; frame-ancestors 'none'; object-src 'none'; form-action 'none'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:";
        }

        if ($this->useAccelRedirect()) {
            $headers['X-Accel-Redirect'] = '/_internal_docs/'.implode('/', array_map('rawurlencode', explode('/', $file)));
            $headers['X-Accel-Buffering'] = 'no';

            return response('', 200, $headers);
        }

        return new class($target, $headers) extends StreamedResponse
        {
            public function __construct(private readonly string $path, array $headers)
            {
                parent::__construct(function (): void {
                    readfile($this->path);
                }, 200, $headers);
            }

            // Explicit in-process reads preserve the response contract without consuming the HTTP stream.
            public function getContent(): string|false
            {
                if ($this->streamed) {
                    return '';
                }

                ob_start();
                try {
                    readfile($this->path);

                    return ob_get_contents();
                } finally {
                    ob_end_clean();
                }
            }
        };
    }

    private function useAccelRedirect(): bool
    {
        if ($this->accelRedirect !== null) {
            return $this->accelRedirect;
        }

        $configured = config('identity.documentation.accel_redirect');
        if ($configured !== null) {
            return (bool) $configured;
        }

        return in_array(strtolower(trim((string) getenv('IDENTITY_DOCS_X_ACCEL_REDIRECT'))), ['1', 'true', 'yes', 'on'], true);
    }

    /** VitePress emits ASCII segments, including @ in local-search chunk names. */
    public static function safePath(string $path): bool
    {
        return preg_match('~\A[A-Za-z0-9_@-][A-Za-z0-9_@.\-]*(?:/[A-Za-z0-9_@-][A-Za-z0-9_@.\-]*)*\z~', $path) === 1;
    }
}
