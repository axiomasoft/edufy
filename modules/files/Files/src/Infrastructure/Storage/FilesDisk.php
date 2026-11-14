<?php

declare(strict_types=1);

namespace Files\Infrastructure\Storage;

use Files\Contracts\FileBytes;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/** Bytes live only on the files disk. The key is never returned to a caller. */
final class FilesDisk implements FileBytes
{
    public function put(string $key, string $bytes): void
    {
        $this->assertInsideRoot($key);
        $this->disk()->put($key, $bytes);
    }

    public function get(string $key): string
    {
        $this->assertInsideRoot($key);

        return $this->disk()->get($key);
    }

    public function delete(string $key): void
    {
        if (! $this->insideRoot($key) || ! $this->disk()->exists($key)) {
            return;
        }
        $this->disk()->delete($key);
    }

    public function exists(string $key): bool
    {
        return $this->insideRoot($key) && $this->disk()->exists($key);
    }

    private function assertInsideRoot(string $key): void
    {
        if (! $this->insideRoot($key)) {
            throw new InvalidArgumentException('File storage key escapes the files disk.');
        }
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

    private function disk(): Filesystem
    {
        return Storage::build([
            'driver' => 'local',
            'root' => storage_path('app/files'),
            'throw' => true,
        ]);
    }
}
