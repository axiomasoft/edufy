<?php

declare(strict_types=1);

namespace Edufy\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeRest
{
    public function __construct(
        public HttpMethod $method,
        public string $path,
        public int $statusCode = 200,
    ) {
        if (! str_starts_with($path, '/') || str_contains($path, '..')) {
            throw new InvalidArgumentException(sprintf('ExposeRest path "%s" must start with "/" and contain no "..".', $path));
        }
        if ($statusCode < 200 || $statusCode > 299) {
            throw new InvalidArgumentException(sprintf('ExposeRest statusCode %d must be 2xx.', $statusCode));
        }
    }
}
