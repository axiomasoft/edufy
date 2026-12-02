<?php

declare(strict_types=1);

namespace Files\Contracts;

use InvalidArgumentException;
use RuntimeException;

/** Owner storage for immutable file bytes. Keys never leave Files. */
interface FileBytes
{
    public const string CANONICAL_DISK = 'files';

    /**
     * @throws InvalidArgumentException If the key escapes the store or traverses a symbolic link.
     * @throws RuntimeException If the bytes cannot be written.
     */
    public function put(string $key, string $bytes): void;

    /**
     * @throws InvalidArgumentException If the key escapes the store or traverses a symbolic link.
     * @throws RuntimeException If the bytes are missing or cannot be read.
     */
    public function get(string $key): string;

    /**
     * @throws InvalidArgumentException If the key escapes the store or traverses a symbolic link.
     * @throws RuntimeException If deletion fails or the object remains after deletion.
     */
    public function delete(string $key): void;

    /** Invalid keys and missing objects return false. */
    public function exists(string $key): bool;
}
