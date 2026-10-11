<?php

declare(strict_types=1);

namespace Files\Infrastructure\Storage;

use Files\Contracts\FileBytes;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/** Bytes live only on the files disk. The key is never returned to a caller. */
final class FilesDisk implements FileBytes
{
    public function put(string $key, string $bytes): void
    {
        $this->disk()->put($key, $bytes);
    }

    public function get(string $key): string
    {
        return $this->disk()->get($key);
    }

    public function delete(string $key): void
    {
        if ($this->disk()->exists($key)) {
            $this->disk()->delete($key);
        }
    }

    public function exists(string $key): bool
    {
        return $this->disk()->exists($key);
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
