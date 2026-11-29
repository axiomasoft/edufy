<?php

declare(strict_types=1);

namespace Files\Contracts;

interface ReadableFileBytes extends FileBytes
{
    /** @return resource A read-only stream that the caller must close. */
    public function readStream(string $key);

    /** Path relative to the local disk root for internal delivery, or null for remote bytes. */
    public function localAccelPath(string $key): ?string;
}
