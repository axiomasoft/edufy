<?php

declare(strict_types=1);

namespace Edufy\Testing;

use RuntimeException;

/**
 * NDJSON journal tracking disposable test databases/resources for safe reaping.
 */
final class TestRunJournal
{
    public function __construct(private readonly string $path) {}

    /** @param array<string, scalar|null> $entry */
    public function record(array $entry): void
    {
        $dir = dirname($this->path);
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException(sprintf('Cannot create journal directory "%s".', $dir));
        }
        $row = ['recorded_at' => gmdate(DATE_ATOM), 'pid' => getmypid()] + $entry;
        $line = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        $fp = fopen($this->path, 'ab');
        if ($fp === false) {
            throw new RuntimeException(sprintf('Cannot open test journal "%s".', $this->path));
        }
        try {
            if (! flock($fp, LOCK_EX)) {
                throw new RuntimeException(sprintf('Cannot lock test journal "%s".', $this->path));
            }
            fwrite($fp, $line);
            fflush($fp);
        } finally {
            flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /** @return list<array<string, mixed>> */
    public function entries(): array
    {
        if (! is_file($this->path)) {
            return [];
        }
        $out = [];
        foreach (file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $row */
                $row = [];
                foreach ($decoded as $k => $v) {
                    $row[(string) $k] = $v;
                }
                $out[] = $row;
            }
        }

        return $out;
    }
}
