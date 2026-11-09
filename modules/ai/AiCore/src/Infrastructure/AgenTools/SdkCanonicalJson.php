<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\AgenTools;

use AgenTools\Schema\Canonicalizer;
use AgenToolsPlatform\Core\Common\CanonicalJson;

/** Reuse the pinned SDK encoder, including duplicate-key rejection and object/array identity. */
final readonly class SdkCanonicalJson implements CanonicalJson
{
    public function __construct(private Canonicalizer $encoder) {}

    public function canonicalize(mixed $value): string
    {
        return $this->encoder->canonicalize($value);
    }

    public function canonicalizeJson(string $json): string
    {
        return $this->encoder->canonicalizeJson($json);
    }
}
