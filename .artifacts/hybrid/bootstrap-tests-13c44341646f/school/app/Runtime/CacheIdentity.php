<?php

declare(strict_types=1);

namespace App\Runtime;

use RuntimeException;

/** Standard-library only: required before Composer by the entrypoint. */
final class CacheIdentity
{
    public const FILES = ['config' => 'config.php', 'routes' => 'routes-v7.php', 'events' => 'events.php', 'services' => 'services.php', 'packages' => 'packages.php'];

    public function __construct(private readonly array $selection) {}

    public function root(): string
    {
        return $this->selection['cache_root'];
    }

    public function path(string $kind): string
    {
        $filename = self::FILES[$kind] ?? throw new RuntimeException('Unknown cache kind.');
        $this->verify();

        return $this->root().'/'.$filename;
    }

    public function verify(): void
    {
        $root = $this->root();
        edufy_runtime_path($this->selection['base_path'], substr($root, strlen($this->selection['base_path']) + 1));
        if (! file_exists($root)) {
            return;
        }
        if (! is_dir($root)) {
            throw new RuntimeException('Cache root must be a directory.');
        }
        $identityPath = $root.'/identity.json';
        if (! is_file($identityPath) || is_link($identityPath)) {
            throw new RuntimeException('Existing cache generation requires identity.json.');
        }
        $identity = edufy_runtime_json($identityPath);
        foreach ($this->identityFields() as $key => $value) {
            if (($identity[$key] ?? null) !== $value) {
                throw new RuntimeException('Cache identity mismatch: '.$key);
            }
        }
        $files = $identity['files'] ?? null;
        $absent = $identity['absent'] ?? null;
        if (! is_array($files) || ! is_array($absent)) {
            throw new RuntimeException('Cache receipt requires files and absent lists.');
        }
        $coverage = [...array_keys($files), ...$absent];
        sort($coverage);
        $expected = array_values(self::FILES);
        sort($expected);
        if ($coverage !== $expected) {
            throw new RuntimeException('Cache receipt coverage is not exact.');
        }
        foreach (scandir($root) as $filename) {
            if (in_array($filename, ['.', '..', 'identity.json', '.lock'], true)) {
                continue;
            }
            if (! array_key_exists($filename, $files) || is_link($root.'/'.$filename)) {
                throw new RuntimeException('Unsealed cache file: '.$filename);
            }
        }
        foreach ($files as $filename => $digest) {
            $path = $root.'/'.$filename;
            if (! is_file($path) || ! is_string($digest) || ! hash_equals($digest, hash_file('sha256', $path))) {
                throw new RuntimeException('Cache payload digest mismatch: '.$filename);
            }
        }
        foreach ($absent as $filename) {
            if (file_exists($root.'/'.$filename) || is_link($root.'/'.$filename)) {
                throw new RuntimeException('Unexpected cache payload: '.$filename);
            }
        }
    }

    public function write(string $kind, string $contents): void
    {
        $filename = self::FILES[$kind] ?? throw new RuntimeException('Unknown cache kind.');
        $this->verify();
        if (is_file($this->root().'/identity.json') && (edufy_runtime_json($this->root().'/identity.json')['sealed'] ?? false)) {
            throw new RuntimeException('A published cache generation is immutable.');
        }
        if (! is_dir($this->root()) && ! mkdir($this->root(), 0700, recursive: true) && ! is_dir($this->root())) {
            throw new RuntimeException('Cannot create cache generation.');
        }
        $lock = fopen($this->root().'/.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock cache generation.');
        }
        try {
            $identity = is_file($this->root().'/identity.json')
                ? edufy_runtime_json($this->root().'/identity.json')
                : $this->identityFields() + ['generation' => bin2hex(random_bytes(12)), 'files' => [], 'absent' => array_values(self::FILES), 'sealed' => false];
            if ($identity['sealed'] ?? false) {
                throw new RuntimeException('A published cache generation is immutable.');
            }
            $this->replace($filename, $contents);
            $identity['files'][$filename] = hash('sha256', $contents);
            $identity['absent'] = array_values(array_diff($identity['absent'], [$filename]));
            $this->replace('identity.json', json_encode($identity, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->verify();
    }

    public function seal(bool $hasRoutes): void
    {
        $this->verify();
        $identity = edufy_runtime_json($this->root().'/identity.json');
        $expectedAbsent = $hasRoutes ? [] : ['routes-v7.php'];
        if ($identity['absent'] !== $expectedAbsent) {
            throw new RuntimeException('Cannot publish an incomplete cache bundle.');
        }
        $identity['sealed'] = true;
        $this->replace('identity.json', json_encode($identity, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (array_keys($identity['files']) as $filename) {
            chmod($this->root().'/'.$filename, 0444);
        }
        chmod($this->root().'/identity.json', 0444);
    }

    private function identityFields(): array
    {
        return ['schema_version' => 1, ...array_intersect_key($this->selection, array_flip(['runtime', 'process', 'revision', 'composition_sha256', 'artifact_sha256']))];
    }

    private function replace(string $filename, string $contents): void
    {
        $temporary = tempnam($this->root(), '.writing-');
        if ($temporary === false || file_put_contents($temporary, $contents) !== strlen($contents)) {
            throw new RuntimeException('Cannot write cache output.');
        }
        chmod($temporary, 0600);
        if (! rename($temporary, $this->root().'/'.$filename)) {
            @unlink($temporary);
            throw new RuntimeException('Cannot publish cache output.');
        }
    }
}
