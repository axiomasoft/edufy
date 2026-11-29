<?php

declare(strict_types=1);

namespace Files\Contracts;

/** Creates an immutable object with If-None-Match: "*" semantics. */
interface ConditionalFileWrite
{
    public function putIfAbsent(string $key, string $bytes, string $expectedSha256): ConditionalWriteResult;
}
