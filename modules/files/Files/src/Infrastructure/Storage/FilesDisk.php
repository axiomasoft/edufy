<?php

declare(strict_types=1);

namespace Files\Infrastructure\Storage;

use Aws\S3\S3Client;
use Composer\InstalledVersions;
use Files\Contracts\ConditionalFileWrite;
use Files\Contracts\ConditionalWriteResult;
use Files\Contracts\ReadableFileBytes;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use League\Flysystem\PathPrefixer;
use League\Flysystem\WhitespacePathNormalizer;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** Bytes live only on the files disk. The key is never returned to a caller. */
final class FilesDisk implements ConditionalFileWrite, ReadableFileBytes
{
    public function diskName(): string
    {
        return (string) config('files.storage.disk', self::CANONICAL_DISK);
    }

    public function put(string $key, string $bytes): void
    {
        $this->assertInsideRoot($key);
        if ($this->disk()->put($key, $bytes) === false) {
            throw new RuntimeException("Failed to write file bytes for key: {$key}");
        }
    }

    public function putIfAbsent(string $key, string $bytes, string $expectedSha256): ConditionalWriteResult
    {
        $this->assertInsideRoot($key);
        $expectedSha256 = strtolower($expectedSha256);
        if (! hash_equals($expectedSha256, hash('sha256', $bytes))) {
            throw new InvalidArgumentException('Expected SHA-256 does not match payload bytes.');
        }

        $key = (new WhitespacePathNormalizer)->normalizePath($key);

        return match ($this->driver()) {
            'local' => $this->putLocalIfAbsent($key, $bytes, $expectedSha256),
            's3' => $this->putS3IfAbsent($key, $bytes, $expectedSha256),
            default => throw new InvalidArgumentException('Unsupported files storage driver: '.$this->driver()),
        };
    }

    private function putLocalIfAbsent(string $key, string $bytes, string $expectedSha256): ConditionalWriteResult
    {
        $target = $this->localRoot().'/'.$key;
        $directory = dirname($target);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create the file storage directory.');
        }
        $this->assertInsideRoot($key);

        $temporary = tempnam($directory, '.tmp-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create a temporary file for conditional storage.');
        }
        try {
            if (dirname($temporary) !== realpath($directory)) {
                throw new RuntimeException('Temporary file is outside the file storage directory.');
            }
            $stream = fopen($temporary, 'wb');
            if ($stream === false) {
                throw new RuntimeException('Cannot open the temporary file for conditional storage.');
            }
            try {
                if (fwrite($stream, $bytes) !== strlen($bytes) || ! fflush($stream)
                    || ! chmod($temporary, 0666 & ~umask()) || ! fsync($stream)) {
                    throw new RuntimeException('Cannot persist all bytes for conditional storage.');
                }
            } finally {
                fclose($stream);
            }

            $this->assertInsideRoot($key);
            if (@link($temporary, $target)) {
                return ConditionalWriteResult::Stored;
            }

            $this->assertInsideRoot($key);
            $existing = is_file($target) ? hash_file('sha256', $target) : false;
            if ($existing === false) {
                throw new RuntimeException('Cannot publish the temporary file or read an existing object.');
            }

            return hash_equals($expectedSha256, $existing)
                ? ConditionalWriteResult::AlreadyExists412
                : ConditionalWriteResult::Conflict409;
        } finally {
            unlink($temporary);
        }
    }

    private function putS3IfAbsent(string $key, string $bytes, string $expectedSha256): ConditionalWriteResult
    {
        $disk = $this->s3Disk();
        $config = $disk->getConfig();
        $prefixer = new PathPrefixer($config['root']);
        $client = $disk->getClient();
        if (! $client->getApi()->getOperation('PutObject')->getInput()->hasMember('IfNoneMatch')) {
            throw new RuntimeException('The installed S3 SDK does not support conditional PutObject.');
        }
        try {
            $client->putObject([
                'Bucket' => $config['bucket'],
                'Key' => $prefixer->prefixPath($key),
                'Body' => $bytes,
                'IfNoneMatch' => '*',
            ]);
        } catch (RuntimeException $error) {
            $response = is_callable([$error, 'getResponse']) ? $error->getResponse() : null;
            if (! $response instanceof ResponseInterface || $response->getStatusCode() !== 412) {
                throw $error;
            }

            $stream = $disk->readStream($key);
            if (! is_resource($stream)) {
                throw new RuntimeException('Cannot open existing S3 object for checksum verification.');
            }
            try {
                $context = hash_init('sha256');
                hash_update_stream($context, $stream);
                if (! feof($stream)) {
                    throw new RuntimeException('Cannot read the complete S3 object for checksum verification.');
                }

                return hash_equals($expectedSha256, hash_final($context))
                    ? ConditionalWriteResult::AlreadyExists412
                    : ConditionalWriteResult::Conflict409;
            } finally {
                fclose($stream);
            }
        }

        return ConditionalWriteResult::Stored;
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
        if ($this->driver() !== 'local') {
            return null;
        }
        $this->assertInsideRoot($key);
        if (str_contains($key, '\\')) {
            return null;
        }

        $root = $this->localRoot();
        $realRoot = realpath($root);
        // A custom accel root must match the alias configured in Nginx.
        $accelRoot = config('files.storage.accel_root', '/var/www/html/storage/app/files');
        if ($realRoot === false || ! is_string($accelRoot) || ! str_starts_with($accelRoot, '/') || $realRoot !== realpath($accelRoot)) {
            return null;
        }

        $path = $root.'/'.$key;
        $realPath = realpath($path);
        if ($realPath === false || ! str_starts_with($realPath, rtrim($realRoot, '/').'/')
            || ! is_file($path) || is_link($path)) {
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
        return $this->unsafePathReason($key) === null && $this->disk()->fileExists($key);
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

        if ($this->driver() !== 'local') {
            return null;
        }

        $root = $this->localRoot();
        clearstatcache(true);
        for ($ancestor = $root; $ancestor !== dirname($ancestor); $ancestor = dirname($ancestor)) {
            if (is_link($ancestor)) {
                return 'File storage key cannot traverse a symbolic link.';
            }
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
                if ($realCandidate === false || ! str_starts_with($realCandidate, rtrim($realRoot, '/').'/')) {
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
        return match ($this->driver()) {
            'local' => Storage::build([
                'driver' => 'local',
                'root' => $this->localRoot(),
                'throw' => true,
                'lazy_root_creation' => true,
            ]),
            's3' => $this->s3Disk(),
            default => throw new InvalidArgumentException('Unsupported files storage driver: '.$this->driver()),
        };
    }

    private function s3Disk(): AwsS3V3Adapter
    {
        if (! InstalledVersions::isInstalled('league/flysystem-aws-s3-v3')
            || ! InstalledVersions::isInstalled('aws/aws-sdk-php')
            || ! class_exists(\League\Flysystem\AwsS3V3\AwsS3V3Adapter::class)
            || ! class_exists(S3Client::class)) {
            throw new RuntimeException('Files S3 storage is trigger-gated and requires league/flysystem-aws-s3-v3.');
        }

        $config = (array) config('files.storage.s3', []);

        $config['root'] = (string) ($config['prefix'] ?? 'files');
        unset($config['prefix']);

        return Storage::build([
            ...$config,
            'driver' => 's3',
            'throw' => true,
            'stream_reads' => true,
        ]);
    }

    private function driver(): string
    {
        return (string) config('files.storage.driver', 'local');
    }

    private function localRoot(): string
    {
        $root = (string) config('files.storage.local_root', storage_path('app/files'));
        if (trim($root) === '') {
            throw new InvalidArgumentException('FILES_STORAGE_LOCAL_ROOT must not be empty.');
        }

        $directory = rtrim($root, '/');

        return $directory === '' ? $root : $directory;
    }
}
