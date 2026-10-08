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
        $lock = $this->lock(LOCK_SH);
        try {
            $this->verifyUnlocked();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function verifyUnlocked(): void
    {
        $root = $this->root();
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
        if (! in_array($this->selection['context'], ['build', 'test'], true) && ! in_array($kind, ['packages', 'services'], true)) {
            throw new RuntimeException('Only the explicit build runner may compile this cache kind.');
        }
        $this->initialize();
        $lock = $this->lock(LOCK_EX);
        try {
            $this->verifyUnlocked();
            $identity = edufy_runtime_json($this->root().'/identity.json');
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
        if (! in_array($this->selection['context'], ['build', 'test'], true)) {
            throw new RuntimeException('Only the explicit build runner may publish cache bundles.');
        }
        $lock = $this->lock(LOCK_EX);
        try {
            $this->verifyUnlocked();
            $identity = edufy_runtime_json($this->root().'/identity.json');
            $expectedAbsent = $hasRoutes ? [] : ['routes-v7.php'];
            if ($identity['absent'] !== $expectedAbsent) {
                throw new RuntimeException('Cannot publish an incomplete cache bundle; absent: '.implode(', ', $identity['absent']));
            }
            $identity['sealed'] = true;
            $this->replace('identity.json', json_encode($identity, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            foreach (array_keys($identity['files']) as $filename) {
                chmod($this->root().'/'.$filename, 0444);
            }
            chmod($this->root().'/identity.json', 0444);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function initialize(): void
    {
        $root = $this->root();
        edufy_runtime_path($this->selection['base_path'], substr($root, strlen($this->selection['base_path']) + 1));
        if (file_exists($root)) {
            return;
        }
        $parent = dirname($root);
        if (! is_dir($parent) && ! @mkdir($parent, 0700, recursive: true) && ! is_dir($parent)) {
            throw new RuntimeException('Cannot create cache parent.');
        }
        $temporary = $parent.'/.initializing-'.bin2hex(random_bytes(12));
        if (! mkdir($temporary, 0700)) {
            throw new RuntimeException('Cannot initialize cache generation.');
        }
        try {
            $identity = $this->identityFields() + ['generation' => bin2hex(random_bytes(12)), 'files' => [], 'absent' => array_values(self::FILES), 'sealed' => false];
            if (file_put_contents($temporary.'/identity.json', json_encode($identity, JSON_THROW_ON_ERROR)) === false
                || file_put_contents($temporary.'/.lock', '') === false) {
                throw new RuntimeException('Cannot initialize cache receipt.');
            }
            // The root becomes visible only with a complete receipt and lock.
            if (! @rename($temporary, $root) && ! is_dir($root)) {
                throw new RuntimeException('Cannot publish initial cache receipt.');
            }
        } finally {
            if (is_dir($temporary)) {
                @unlink($temporary.'/identity.json');
                @unlink($temporary.'/.lock');
                rmdir($temporary);
            }
        }
    }

    private function lock(int $operation)
    {
        $path = $this->root().'/.lock';
        if (! is_file($path) || is_link($path)) {
            throw new RuntimeException('Cache generation requires its original lock.');
        }
        $lock = fopen($path, 'r');
        if ($lock === false || ! flock($lock, $operation)) {
            throw new RuntimeException('Cannot lock cache generation.');
        }

        return $lock;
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
