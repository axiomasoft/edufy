<?php

declare(strict_types=1);

namespace Showcase\Application\Ports\Community;

/** Local consumer copy of Social/Contracts/SocialGroupRef (owner: community); owning protocol not configured. */
final readonly class SocialGroupRef
{
    public function __construct(public string $ref) {}
}
