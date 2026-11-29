<?php

declare(strict_types=1);

namespace Files\Infrastructure\Storage;

use Files\Contracts\ReadableFileBytes;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/** Bytes live only on the files disk. The key is never returned to a caller. */
final class FilesDisk implements ReadableFileBytes
{
    public const string CANONICAL_DISK = 'files';

    public function diskName(): string
    {
        return self::CANONICAL_DISK;
    }

    public function put(string $key, string $bytes): void
    {
        $this->assertInsideRoot($key);
        if ($this->disk()->put($key, $bytes) === false) {
            throw new RuntimeException("Failed to write file bytes for key: {$key}");
        }
    }

    public function get(string $key): string
    {
        $this->assertInsideRoot($key);

        $bytes = $this->disk()->get($key);
        if (! is_string($bytes)) {
            throw new RuntimeException("File bytes not found for key: {$key}");
        }

        return $bytes;
    }

    /** @return resource */
    public function readStream(string $key)
    {
        $this->assertInsideRoot($key);

        $stream = $this->disk()->readStream($key);
        if (! is_resource($stream)) {
            throw new RuntimeException('Cannot open file byte stream.');
        }

        return $stream;
    }

    public function localAccelPath(string $key): ?string
    {
        $this->assertInsideRoot($key);
        if (str_contains($key, '\\')) {
            return null;
        }

        $root = $this->root();
        $realRoot = realpath($root);
        // A custom accel root must match the alias configured in Nginx.
        $accelRoot = config('files.storage.accel_root', '/var/www/html/storage/app/files');
        if ($realRoot === false || ! is_string($accelRoot) || ! str_starts_with($accelRoot, '/') || $realRoot !== realpath($accelRoot)) {
            return null;
        }

        $path = $root.'/'.$key;
        $realPath = realpath($path);
        if ($realPath === false || ! str_starts_with($realPath, $realRoot.DIRECTORY_SEPARATOR)
            || ! is_file($path) || is_link($path) || $this->disk()->getConfig()['driver'] !== 'local') {
            return null;
        }

        return preg_replace('#/+#', '/', $key);
    }

    public function delete(string $key): void
    {
        $this->assertInsideRoot($key);
        $disk = $this->disk();
        if ($disk->exists($key) && (! $disk->delete($key) || $disk->exists($key))) {
            throw new RuntimeException("Failed to delete file bytes for key: {$key}");
        }
    }

    public function exists(string $key): bool
    {
        return $this->unsafePathReason($key) === null && $this->disk()->exists($key);
    }

    private function assertInsideRoot(string $key): void
    {
        $reason = $this->unsafePathReason($key);
        if ($reason !== null) {
            throw new InvalidArgumentException($reason);
        }
    }

    private function unsafePathReason(string $key): ?string
    {
        if (! $this->insideRoot($key)) {
            return 'File storage key escapes the files disk.';
        }

        $root = $this->root();
        clearstatcache(true);
        if (is_link($root)) {
            return 'File storage key cannot traverse a symbolic link.';
        }
        $realRoot = realpath($root);
        $candidate = $root;
        // Flysystem treats backslashes as separators and ignores empty segments.
        foreach (explode('/', str_replace('\\', '/', $key)) as $segment) {
            if ($segment === '') {
                continue;
            }
            $candidate .= '/'.$segment;
            if (is_link($candidate)) {
                return 'File storage key cannot traverse a symbolic link.';
            }
            if ($realRoot !== false && file_exists($candidate)) {
                $realCandidate = realpath($candidate);
                if ($realCandidate === false || ! str_starts_with($realCandidate, $realRoot.DIRECTORY_SEPARATOR)) {
                    return 'File storage key escapes the files disk.';
                }
            }
        }

        return null;
    }

    /** Reject absolute paths and '.' / '..' segments. Ordinary relative keys (versions/{uuid}) stay valid. */
    private function insideRoot(string $key): bool
    {
        if ($key === '' || str_contains($key, "\0") || preg_match('/^[a-z]:/i', $key) === 1 || str_starts_with($key, '/') || str_starts_with($key, '\\')) {
            return false;
        }
        foreach (preg_split('/[\\\\\\/]/', $key) ?: [] as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::build([
            'driver' => 'local',
            'root' => $this->root(),
            'throw' => true,
        ]);
    }

    private function root(): string
    {
        return storage_path('app/files');
    }
}
