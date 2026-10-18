<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

/** Local consumer copy of Social/Contracts/SocialPostRef (owner: community); owning protocol not configured. */
final readonly class SocialPostRef
{
    public function __construct(public string $ref) {}
}
