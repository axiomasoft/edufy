<?php

declare(strict_types=1);

namespace Edufy\Kernel\Lifecycle;

use Closure;

interface RetentionReaderRegistrar
{
    public function register(string $id, string $readerClass, Closure $factory): void;
}
